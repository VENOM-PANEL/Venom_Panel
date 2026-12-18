#!/usr/bin/env python3
"""Venom VPS helper (venom-vpsd).

Runs as root and watches /var/lib/venom/vps/requests for JSON requests from the
panel. It provisions and controls *real* QEMU virtual machines:

  * /dev/kvm present and usable -> KVM accelerated VPS
  * otherwise                   -> TCG (noKVM) VPS, real but slower

The panel never passes shell strings. Every action is a whitelisted operation
with validated arguments. Each VM gets an overlay qcow2 disk, a cloud-init seed
(Linux), a serial log, a QEMU monitor socket and a VNC password under
/var/lib/venom/vps/instances/<uuid>/.
"""

from __future__ import annotations

import base64
import json
import hashlib
import os
import re
import secrets
import select
import shlex
import shutil
import signal
import socket
import socketserver
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request
import uuid as uuidlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

VERSION = "2.0.2"
ROOT = Path(os.environ.get("VENOM_VPS_ROOT", "/var/lib/venom/vps"))
REQUESTS = ROOT / "requests"
STATUS = ROOT / "status"
INSTANCES = ROOT / "instances"
IMAGES = ROOT / "images"
VNC_TOKENS = ROOT / "vnc-tokens"
CAPABILITIES = ROOT / "capabilities.json"
SNAPSHOT = ROOT / "instances.json"
LOG = ROOT / "helper.log"
API_PORT = int(os.environ.get("VENOM_API_PORT", "8787"))
# Remote nodes expose the API through the Wings port proxy; keep the helper
# itself on loopback there. Direct installs still default to all interfaces.
API_HOST = os.environ.get("VENOM_API_HOST", "0.0.0.0")
API_TOKEN_FILE = Path(os.environ.get("VENOM_API_TOKEN_FILE", "/etc/venom/vps-api.token"))

UUID_RE = re.compile(r"^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$")
NAME_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$")
HOSTNAME_RE = re.compile(r"^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$")
KEY_RE = re.compile(r"^[a-z0-9][a-z0-9._-]{0,63}$")
BACKUP_RE = re.compile(r"^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$")

IMAGES_CATALOG = {
    "debian-12": {
        "os": "linux",
        "label": "Debian 12 (Bookworm)",
        "url": "https://cloud.debian.org/images/cloud/bookworm/latest/debian-12-genericcloud-amd64.qcow2",
    },
    "debian-11": {
        "os": "linux",
        "label": "Debian 11 (Bullseye)",
        "url": "https://cloud.debian.org/images/cloud/bullseye/latest/debian-11-genericcloud-amd64.qcow2",
    },
    "ubuntu-24.04": {
        "os": "linux",
        "label": "Ubuntu 24.04 LTS",
        "url": "https://cloud-images.ubuntu.com/minimal/releases/noble/release/ubuntu-24.04-minimal-cloudimg-amd64.img",
    },
    "ubuntu-22.04": {
        "os": "linux",
        "label": "Ubuntu 22.04 LTS",
        "url": "https://cloud-images.ubuntu.com/minimal/releases/jammy/release/ubuntu-22.04-minimal-cloudimg-amd64.img",
    },
    "ubuntu-20.04": {
        "os": "linux",
        "label": "Ubuntu 20.04 LTS",
        "url": "https://cloud-images.ubuntu.com/minimal/releases/focal/release/ubuntu-20.04-minimal-cloudimg-amd64.img",
    },
    "almalinux-9": {
        "os": "linux",
        "label": "AlmaLinux 9",
        "url": "https://repo.almalinux.org/almalinux/9/cloud/x86_64/images/AlmaLinux-9-GenericCloud-latest.x86_64.qcow2",
    },
    "almalinux-8": {
        "os": "linux",
        "label": "AlmaLinux 8",
        "url": "https://repo.almalinux.org/almalinux/8/cloud/x86_64/images/AlmaLinux-8-GenericCloud-latest.x86_64.qcow2",
    },
    "rockylinux-9": {
        "os": "linux",
        "label": "Rocky Linux 9",
        "url": "https://download.rockylinux.org/pub/rocky/9/images/x86_64/Rocky-9-GenericCloud-Base.latest.x86_64.qcow2",
    },
    "rockylinux-8": {
        "os": "linux",
        "label": "Rocky Linux 8",
        "url": "https://download.rockylinux.org/pub/rocky/8/images/x86_64/Rocky-8-GenericCloud-Base.latest.x86_64.qcow2",
    },
    "centos-stream-9": {
        "os": "linux",
        "label": "CentOS Stream 9",
        "url": "https://cloud.centos.org/centos/9-stream/x86_64/images/CentOS-Stream-GenericCloud-9-latest.x86_64.qcow2",
    },
    "fedora-43": {
        "os": "linux",
        "label": "Fedora Cloud 43",
        "url": "https://download.fedoraproject.org/pub/fedora/linux/releases/43/Cloud/x86_64/images/Fedora-Cloud-Base-Generic-43-1.6.x86_64.qcow2",
    },
    "opensuse-leap-15.6": {
        "os": "linux",
        "label": "openSUSE Leap 15.6",
        "url": "https://download.opensuse.org/distribution/leap/15.6/appliances/openSUSE-Leap-15.6-Minimal-VM.x86_64-Cloud.qcow2",
    },
    "arch-linux": {
        "os": "linux",
        "label": "Arch Linux (rolling)",
        "url": "https://geo.mirror.pkgbuild.com/images/latest/Arch-Linux-x86_64-cloudimg.qcow2",
    },
    "windows-11": {
        "os": "windows",
        "label": "Windows 11 (bring your own qcow2)",
        "url": "",
    },
}

CREATE_LOCK = threading.RLock()
BACKUP_LOCK = threading.Lock()
THREADS: list[threading.Thread] = []


# ---------------------------------------------------------------------------
# utilities
# ---------------------------------------------------------------------------


def now() -> int:
    return int(time.time())


def log(message: str) -> None:
    line = time.strftime("%Y-%m-%d %H:%M:%S") + " " + message
    print(line, flush=True)
    try:
        with LOG.open("a", encoding="utf-8") as handle:
            handle.write(line + "\n")
    except OSError:
        pass


def write_json(path: Path, data: dict | list, mode: int = 0o644, group: str | None = None) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(path.name + ".tmp")
    tmp.write_text(json.dumps(data, indent=2) + "\n", encoding="utf-8")
    os.replace(tmp, path)
    try:
        os.chmod(path, mode)
        if group:
            shutil.chown(path, group=group)
    except (LookupError, PermissionError, OSError):
        # A standalone node may not have the panel group; keep the file readable.
        if group:
            os.chmod(path, 0o644)


def read_json(path: Path, default=None):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return default


def run(cmd: list[str], timeout: int = 120, input_text: str | None = None) -> subprocess.CompletedProcess:
    return subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, input=input_text)


def output_of(cmd: list[str], timeout: int = 60) -> str:
    result = run(cmd, timeout=timeout)
    return (result.stdout or "") + (result.stderr or "")


def qemu_binary() -> str:
    return shutil.which("qemu-system-x86_64") or "qemu-system-x86_64"


def qemu_img() -> str:
    return shutil.which("qemu-img") or "qemu-img"


def genisoimage() -> str | None:
    for name in ("genisoimage", "mkisofs", "xorriso"):
        found = shutil.which(name)
        if found:
            return found
    return None


def has_kvm() -> bool:
    if not os.path.exists("/dev/kvm"):
        return False
    try:
        with open("/dev/kvm", "r+b"):
            pass
    except OSError:
        return False
    try:
        cpuinfo = Path("/proc/cpuinfo").read_text(encoding="utf-8")
    except OSError:
        return False
    return ("vmx" in cpuinfo) or ("svm" in cpuinfo)


def host_memory_mb() -> int:
    try:
        for line in Path("/proc/meminfo").read_text(encoding="utf-8").splitlines():
            if line.startswith("MemTotal:"):
                return int(line.split()[1]) // 1024
    except (OSError, ValueError, IndexError):
        pass
    return 0


def host_cpus() -> int:
    try:
        return len(os.sched_getaffinity(0))
    except AttributeError:
        return os.cpu_count() or 1


def disk_free_gb(path: Path = ROOT) -> float:
    try:
        return round(shutil.disk_usage(path if path.exists() else Path("/")).free / (1024 ** 3), 1)
    except OSError:
        return 0.0


def instance_dir(instance_uuid: str) -> Path:
    if not UUID_RE.match(instance_uuid):
        raise ValueError("invalid instance uuid")
    return INSTANCES / instance_uuid


def port_free(port: int, host: str = "0.0.0.0") -> bool:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as sock:
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        try:
            sock.bind((host, port))
            return True
        except OSError:
            return False


def allocate_port(start: int, end: int, used: set[int], host: str = "0.0.0.0") -> int:
    for port in range(start, end + 1):
        if port in used:
            continue
        if port_free(port, host):
            used.add(port)
            return port
    raise RuntimeError(f"no free port in range {start}-{end}")


def tail_text(path: Path, limit: int = 100_000) -> str:
    try:
        with path.open("rb") as handle:
            handle.seek(0, os.SEEK_END)
            size = handle.tell()
            handle.seek(max(0, size - limit))
            return handle.read().decode("utf-8", "replace")
    except OSError:
        return ""


def op_update(op_id: str, **fields) -> None:
    path = STATUS / f"{op_id}.json"
    data = read_json(path, {}) or {}
    data.setdefault("id", op_id)
    data.setdefault("created_at", now())
    data.update(fields)
    data["updated_at"] = now()
    write_json(path, data, mode=0o640, group="www-data")


def op_status(op_id: str) -> dict:
    return read_json(STATUS / f"{op_id}.json", {}) or {}


# ---------------------------------------------------------------------------
# capabilities
# ---------------------------------------------------------------------------


def cached_image_path(key: str) -> Path | None:
    if not KEY_RE.match(key):
        return None
    path = IMAGES / f"{key}.qcow2"
    if path.is_file() and path.stat().st_size > 1_000_000:
        return path
    return None


def images_state() -> list[dict]:
    result = []
    for key, item in IMAGES_CATALOG.items():
        cached = cached_image_path(key)
        result.append({
            "key": key,
            "label": item["label"],
            "os": item["os"],
            "cached": cached is not None,
            "size_bytes": cached.stat().st_size if cached else None,
        })
    return result


def capabilities() -> dict:
    kvm = has_kvm()
    version = "unknown"
    try:
        lines = output_of([qemu_binary(), "--version"]).splitlines()
        if lines:
            version = lines[0].strip()
    except Exception:  # noqa: BLE001
        pass

    return {
        "ok": True,
        "version": VERSION,
        "available": REQUESTS.is_dir(),
        "kvm": kvm,
        "accel": "kvm" if kvm else "tcg",
        "mode": "KVM" if kvm else "noKVM (TCG emulation)",
        "qemu": version,
        "qemu_binary": qemu_binary(),
        "genisoimage": genisoimage(),
        "arch": os.uname().machine,
        "cpus": host_cpus(),
        "memory_mb": host_memory_mb(),
        "disk_free_gb": disk_free_gb(),
        "images": images_state(),
        "generated_at": now(),
    }


def all_configs() -> list[dict]:
    result = []
    if not INSTANCES.is_dir():
        return result
    for directory in sorted(INSTANCES.iterdir()):
        if directory.is_dir() and UUID_RE.match(directory.name):
            config = read_json(directory / "config.json")
            if isinstance(config, dict):
                result.append(config)
    return result


def instance_running(instance_uuid: str) -> bool:
    directory = instance_dir(instance_uuid)
    state = read_json(directory / "state.json", {}) or {}
    pid = int(state.get("pid") or read_pid(directory) or 0)
    return bool(pid) and pid_alive(pid)


def reserved_resources() -> dict:
    memory = 0
    vcpu = 0
    ports: set[int] = set()
    displays: set[int] = set()
    for config in all_configs():
        # Stopped machines release their RAM/CPU; only ports and displays stay
        # reserved so a restart keeps the same endpoints.
        instance_uuid = str(config.get("uuid") or "")
        if instance_uuid and instance_running(instance_uuid):
            memory += int(config.get("memory_mb") or 0)
            vcpu += int(config.get("vcpu") or 0)
        for key in ("ssh_port", "rdp_port", "serial_port"):
            if config.get(key):
                ports.add(int(config[key]))
        if config.get("vnc_display"):
            displays.add(int(config["vnc_display"]))
    return {"memory": memory, "vcpu": vcpu, "ports": ports, "displays": displays}


# ---------------------------------------------------------------------------
# image cache
# ---------------------------------------------------------------------------


def is_qcow2(path: Path) -> bool:
    try:
        with path.open("rb") as handle:
            return handle.read(3) == b"QFI"
    except OSError:
        return False


def download(url: str, destination: Path, allowed_hosts: set[str] | None = None) -> None:
    from urllib.parse import urlparse

    parsed = urlparse(url)
    if parsed.scheme != "https" or not parsed.hostname:
        raise ValueError("only https image URLs are allowed")
    if allowed_hosts is not None and parsed.hostname not in allowed_hosts:
        raise ValueError("image host is not allowed")

    destination.parent.mkdir(parents=True, exist_ok=True)
    part = destination.with_name(destination.name + ".part")
    resume = part.stat().st_size if part.exists() else 0
    headers = {"User-Agent": "venom-vpsd/1.1"}
    if resume:
        headers["Range"] = f"bytes={resume}-"
    request = urllib.request.Request(url, headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=60) as response:
            mode = "ab" if resume and response.status == 206 else "wb"
            if mode == "wb":
                resume = 0
            with part.open(mode) as handle:
                shutil.copyfileobj(response, handle, length=1024 * 1024)
    except urllib.error.HTTPError as exc:
        if exc.code == 416 and part.exists():
            pass
        else:
            raise
    os.replace(part, destination)


def extract_first_image(raw: Path, scratch: Path) -> Path | None:
    """Extract the first .qcow2/.img member from a zip or 7z archive."""
    import zipfile

    if zipfile.is_zipfile(raw):
        with zipfile.ZipFile(raw) as archive:
            member = next(
                (name for name in archive.namelist()
                 if name.lower().endswith((".qcow2", ".img", ".raw"))),
                None,
            )
            if not member:
                return None
            with archive.open(member) as source, scratch.open("wb") as destination:
                shutil.copyfileobj(source, destination, length=1024 * 1024)
        return scratch

    try:
        with raw.open("rb") as handle:
            magic = handle.read(6)
    except OSError:
        return None
    if magic.startswith(b"7z\xbc\xaf\x27\x1c"):
        listing = output_of(["7z", "l", "-ba", str(raw)], timeout=300)
        member = next(
            (line.split()[-1] for line in listing.splitlines()
             if line.strip().lower().endswith((".qcow2", ".img", ".raw"))),
            None,
        )
        if not member:
            return None
        with scratch.open("wb") as destination:
            result = subprocess.run(
                ["7z", "x", "-so", str(raw), member],
                stdout=destination, stderr=subprocess.PIPE, timeout=3600,
            )
        if result.returncode != 0:
            return None
        return scratch
    return None


def ensure_base_image(key: str, custom_url: str | None = None) -> Path:
    if not KEY_RE.match(key):
        raise ValueError("invalid image key")
    item = IMAGES_CATALOG.get(key)
    url = (custom_url or (item or {}).get("url") or "").strip()
    if not url:
        raise ValueError("this image needs a WINDOWS_IMAGE_URL / image_url")

    cached = cached_image_path(key)
    if cached:
        return cached

    target = IMAGES / f"{key}.qcow2"
    raw = IMAGES / f"{key}.download"
    allowed = None if custom_url else {
        "cloud.debian.org", "cloud-images.ubuntu.com", "cdimage.ubuntu.com",
        "repo.almalinux.org", "download.rockylinux.org", "cloud.centos.org",
        "download.fedoraproject.org", "download.opensuse.org", "geo.mirror.pkgbuild.com",
    }
    download(url, raw, allowed)

    extracted = extract_first_image(raw, IMAGES / f"{key}.extract")
    if extracted is not None:
        raw.unlink(missing_ok=True)
        raw = extracted

    if is_qcow2(raw):
        os.replace(raw, target)
    else:
        converted = IMAGES / f"{key}.converted.qcow2"
        result = run([qemu_img(), "convert", "-f", "raw", "-O", "qcow2", str(raw), str(converted)], timeout=3600)
        if result.returncode != 0:
            raise RuntimeError("image conversion failed: " + (result.stderr or result.stdout)[:500])
        raw.unlink(missing_ok=True)
        os.replace(converted, target)

    verify = run([qemu_img(), "info", "--output=json", str(target)], timeout=120)
    if verify.returncode != 0:
        target.unlink(missing_ok=True)
        raise RuntimeError("downloaded image is not a valid qcow2")
    return target


# ---------------------------------------------------------------------------
# VM lifecycle
# ---------------------------------------------------------------------------


def instance_config(instance_uuid: str) -> dict:
    config = read_json(instance_dir(instance_uuid) / "config.json")
    if not isinstance(config, dict):
        raise ValueError("instance not found")
    return config


def pid_alive(pid: int) -> bool:
    if pid <= 0:
        return False
    try:
        os.kill(pid, 0)
        return True
    except OSError:
        return False


def read_pid(directory: Path) -> int:
    try:
        return int((directory / "qemu.pid").read_text(encoding="utf-8").strip())
    except (OSError, ValueError):
        return 0


def process_metrics(pid: int) -> dict:
    """Best-effort QEMU process stats (CPU time and resident memory)."""
    metrics: dict = {}
    if pid <= 0 or not pid_alive(pid):
        return metrics
    try:
        content = Path(f"/proc/{pid}/stat").read_text(encoding="utf-8")
        fields = content[content.rfind(")") + 2:].split()
        ticks = os.sysconf("SC_CLK_TCK") or 100
        metrics["cpu_seconds"] = round((int(fields[11]) + int(fields[12])) / ticks, 2)
    except (OSError, ValueError, IndexError):
        pass
    try:
        for line in Path(f"/proc/{pid}/status").read_text(encoding="utf-8").splitlines():
            if line.startswith("VmRSS:"):
                metrics["memory_rss_mb"] = int(line.split()[1]) // 1024
                break
    except (OSError, ValueError):
        pass
    return metrics


def credentials_file(directory: Path) -> dict:
    data = read_json(directory / "credentials.json", {}) or {}
    return data if isinstance(data, dict) else {}


def write_credentials(directory: Path, username: str, password: str) -> None:
    write_json(directory / "credentials.json", {
        "username": username,
        "password": password,
        "updated_at": now(),
    }, mode=0o600)


def instance_credentials(instance_uuid: str) -> dict:
    directory = instance_dir(instance_uuid)
    config = instance_config(instance_uuid)
    data = credentials_file(directory)
    password = str(data.get("password") or "")
    username = str(data.get("username") or "venom")
    if not password and config.get("os") == "linux":
        # Older instances only have the password inside the cloud-init seed.
        try:
            user_data = (directory / "cloud-init" / "user-data").read_text(encoding="utf-8")
            for line in user_data.splitlines():
                stripped = line.strip()
                if stripped.startswith(username + ":"):
                    password = stripped.split(":", 1)[1]
                    break
        except OSError:
            pass
    vnc_password = ""
    try:
        vnc_password = (directory / "vnc.pass").read_text(encoding="utf-8").strip()
    except OSError:
        pass
    state = refresh_state(instance_uuid)
    return {
        "uuid": instance_uuid,
        "username": username,
        "password": password,
        "vnc_password": vnc_password,
        "vnc_port": (5900 + int(state["vnc_display"])) if state.get("vnc_display") else None,
        "serial_port": state.get("serial_port") or config.get("serial_port"),
        "ssh_port": config.get("ssh_port"),
        "rdp_port": config.get("rdp_port"),
        "os": config.get("os", "linux"),
    }


def guest_exec(instance_uuid: str, command: str) -> dict:
    """Run one shell command inside a Linux guest on the node itself.

    The guest SSH port is host-forwarded to the node's loopback interface, so
    only the node can reach it. The panel uses this endpoint for its in-guest
    command runner and SFTP file manager on remote nodes.
    """
    creds = instance_credentials(instance_uuid)
    password = str(creds.get("password") or "")
    username = str(creds.get("username") or "venom")
    port = int(creds.get("ssh_port") or 0)
    if not password or port <= 0:
        raise RuntimeError("Guest SSH credentials are not available yet.")
    result = run(_ssh_command(instance_uuid, command), timeout=90)
    stdout = (result.stdout or "")[:262144]
    stderr = (result.stderr or "")[:262144]
    return {
        "output": (stdout + stderr)[:262144],
        "stdout": stdout,
        "stderr": stderr,
        "exit_code": result.returncode,
    }


def _ssh_command(instance_uuid: str, command: str) -> list[str]:
    creds = instance_credentials(instance_uuid)
    password = str(creds.get("password") or "")
    username = str(creds.get("username") or "venom")
    port = int(creds.get("ssh_port") or 0)
    if not password or port <= 0:
        raise RuntimeError("Guest SSH credentials are not available yet.")
    sshpass = shutil.which("sshpass")
    if not sshpass:
        raise RuntimeError("sshpass is not installed on this node. Run the Venom agent update.")
    return [
        sshpass, "-p", password, "ssh", "-p", str(port),
        "-o", "StrictHostKeyChecking=no",
        "-o", "UserKnownHostsFile=/dev/null",
        "-o", "ConnectTimeout=12",
        "-o", "LogLevel=ERROR",
        f"{username}@127.0.0.1", command,
    ]


def guest_read(instance_uuid: str, path: str) -> str:
    """Return a guest file as base64 so the panel can stream a download."""
    result = subprocess.run(
        _ssh_command(instance_uuid, f"cat -- {shlex.quote(path)}"),
        capture_output=True, timeout=120,
    )
    if result.returncode != 0:
        raise RuntimeError((result.stderr or result.stdout or b"").decode("utf-8", "replace")[:300] or "Could not read that file.")
    return base64.b64encode(result.stdout).decode("ascii")


def guest_write(instance_uuid: str, path: str, content_b64: str) -> None:
    """Write a guest file from base64 content supplied by the panel."""
    try:
        payload = base64.b64decode(content_b64, validate=True)
    except (ValueError, TypeError):
        raise RuntimeError("Invalid file content.")
    result = subprocess.run(
        _ssh_command(instance_uuid, f"cat > {shlex.quote(path)}"),
        input=payload, capture_output=True, timeout=120,
    )
    if result.returncode != 0:
        raise RuntimeError((result.stderr or result.stdout or b"").decode("utf-8", "replace")[:300] or "Could not write that file.")


def backups_dir(directory: Path) -> Path:
    path = directory / "backups"
    path.mkdir(mode=0o750, parents=True, exist_ok=True)
    try:
        os.chmod(path, 0o750)
        shutil.chown(path, "root", "www-data")
    except (LookupError, PermissionError, OSError):
        pass
    return path


def backup_count(directory: Path) -> int:
    folder = directory / "backups"
    if not folder.is_dir():
        return 0
    return len(list(folder.glob("*.json")))


def backup_list(instance_uuid: str) -> list[dict]:
    directory = instance_dir(instance_uuid)
    folder = backups_dir(directory)
    result = []
    for meta_path in folder.glob("*.json"):
        meta = read_json(meta_path, {}) or {}
        if not isinstance(meta, dict):
            continue
        backup_id = str(meta.get("id") or meta_path.stem)
        image = folder / f"{backup_id}.qcow2"
        if not image.is_file():
            continue
        meta["id"] = backup_id
        meta["size_bytes"] = image.stat().st_size
        meta.setdefault("created_at", int(meta_path.stat().st_mtime))
        result.append(meta)
    result.sort(key=lambda item: int(item.get("created_at") or 0), reverse=True)
    return result


def backup_create(instance_uuid: str, op_id: str, label: str = "") -> dict:
    directory = instance_dir(instance_uuid)
    config = instance_config(instance_uuid)
    disk = directory / "disk.qcow2"
    if not disk.is_file():
        raise ValueError("disk image is missing")

    label = str(label or "").strip()[:80] or "Manual backup"
    with BACKUP_LOCK:
        was_running = pid_alive(read_pid(directory))
        if was_running:
            op_update(op_id, message="Pausing the guest for a consistent backup")
            stop_instance(instance_uuid)
            time.sleep(0.6)
        try:
            backup_id = time.strftime("%Y%m%d-%H%M%S", time.gmtime()) + "-" + secrets.token_hex(3)
            folder = backups_dir(directory)
            final = folder / f"{backup_id}.qcow2"
            tmp = folder / f"{backup_id}.qcow2.tmp"
            op_update(op_id, message="Copying the disk image (this can take a few minutes)")
            result = run([
                qemu_img(), "convert", "-O", "qcow2", "-c", str(disk), str(tmp),
            ], timeout=7200)
            if result.returncode != 0 or not tmp.is_file():
                tmp.unlink(missing_ok=True)
                raise RuntimeError("qemu-img convert failed: " + (result.stderr or result.stdout)[:600])
            os.replace(tmp, final)
            os.chmod(final, 0o640)
            try:
                shutil.chown(final, "root", "www-data")
            except (LookupError, PermissionError, OSError):
                pass
            meta = {
                "id": backup_id,
                "label": label,
                "created_at": now(),
                "size_bytes": final.stat().st_size,
                "disk_gb": config.get("disk_gb"),
                "os": config.get("os"),
                "state": "ready",
            }
            write_json(folder / f"{backup_id}.json", meta, mode=0o640, group="www-data")
            op_update(op_id, message="Backup complete")
            return meta
        finally:
            if was_running:
                try:
                    start_instance(instance_uuid)
                except Exception as exc:  # noqa: BLE001
                    log(f"could not restart {instance_uuid} after backup: {exc}")


def backup_restore(instance_uuid: str, backup_id: str, op_id: str) -> dict:
    if not BACKUP_RE.match(str(backup_id)):
        raise ValueError("invalid backup id")
    directory = instance_dir(instance_uuid)
    source = backups_dir(directory) / f"{backup_id}.qcow2"
    if not source.is_file():
        raise ValueError("backup not found")

    with BACKUP_LOCK:
        op_update(op_id, message="Stopping the guest")
        stop_instance(instance_uuid, force=True)
        tmp = directory / "disk.restore.qcow2"
        tmp.unlink(missing_ok=True)
        try:
            op_update(op_id, message="Restoring the disk image")
            result = run([
                qemu_img(), "convert", "-O", "qcow2", str(source), str(tmp),
            ], timeout=7200)
            if result.returncode != 0 or not tmp.is_file():
                raise RuntimeError("qemu-img convert failed: " + (result.stderr or result.stdout)[:600])
            os.replace(tmp, directory / "disk.qcow2")
            op_update(op_id, message="Starting the restored guest")
            start_instance(instance_uuid)
            return {"uuid": instance_uuid, "backup": backup_id, "restored": True}
        finally:
            tmp.unlink(missing_ok=True)


def backup_delete(instance_uuid: str, backup_id: str) -> dict:
    if not BACKUP_RE.match(str(backup_id)):
        raise ValueError("invalid backup id")
    folder = backups_dir(instance_dir(instance_uuid))
    removed = False
    for name in (f"{backup_id}.qcow2", f"{backup_id}.json"):
        path = folder / name
        if path.exists():
            path.unlink()
            removed = True
    if not removed:
        raise ValueError("backup not found")
    return {"uuid": instance_uuid, "backup": backup_id, "deleted": True}


def update_instance_config(instance_uuid: str, payload: dict) -> dict:
    """Update panel-managed resources. CPU/RAM changes need the VM stopped."""
    directory = instance_dir(instance_uuid)
    config = instance_config(instance_uuid)
    state = refresh_state(instance_uuid)
    running = state.get("state") == "running"

    memory = payload.get("memory_mb")
    vcpu = payload.get("vcpu")
    hostname = payload.get("hostname")
    name = payload.get("name")
    autostart = payload.get("autostart")

    if memory is not None:
        memory = int(memory)
        if memory < 256 or memory > host_memory_mb():
            raise ValueError(f"memory must be between 256 and {host_memory_mb()} MB")
    if vcpu is not None:
        vcpu = int(vcpu)
        if vcpu < 1 or vcpu > host_cpus():
            raise ValueError(f"vCPU count must be between 1 and {host_cpus()}")
    if (memory is not None or vcpu is not None) and running:
        raise ValueError("stop the VPS before changing CPU or memory")

    changed_resources = False
    if memory is not None and memory != config.get("memory_mb"):
        config["memory_mb"] = memory
        changed_resources = True
    if vcpu is not None and vcpu != config.get("vcpu"):
        config["vcpu"] = vcpu
        changed_resources = True
    if hostname is not None:
        hostname = str(hostname).strip().lower()
        if not re.match(r"^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$", hostname):
            raise ValueError("hostname must be a valid DNS label")
        config["hostname"] = hostname
    if name is not None:
        name = str(name).strip()
        if not re.match(r"^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$", name):
            raise ValueError("invalid machine name")
        config["name"] = name
        state["name"] = name
    if autostart is not None:
        config["autostart"] = bool(autostart)
    config["updated_at"] = now()
    write_json(directory / "config.json", config)
    state["updated_at"] = now()
    write_json(directory / "state.json", state)
    log(f"updated config for {instance_uuid}"
        + (" (resources)" if changed_resources else ""))
    return public_state(instance_uuid)


def set_autostart(instance_uuid: str, enabled: bool) -> dict:
    directory = instance_dir(instance_uuid)
    config = instance_config(instance_uuid)
    config["autostart"] = bool(enabled)
    write_json(directory / "config.json", config)
    state = read_json(directory / "state.json", {}) or {}
    state["autostart"] = bool(enabled)
    state["updated_at"] = now()
    write_json(directory / "state.json", state)
    return {"uuid": instance_uuid, "autostart": bool(enabled)}


def autostart_instances() -> None:
    for config in all_configs():
        if not config.get("autostart"):
            continue
        instance_uuid = str(config.get("uuid") or "")
        if not UUID_RE.match(instance_uuid):
            continue
        directory = instance_dir(instance_uuid)
        if not (directory / "disk.qcow2").is_file():
            continue
        if pid_alive(read_pid(directory)):
            continue
        try:
            start_instance(instance_uuid)
            log(f"autostart: started {instance_uuid}")
        except Exception as exc:  # noqa: BLE001
            log(f"autostart: could not start {instance_uuid}: {exc}")


def monitor_command(directory: Path, command: str, timeout: float = 5.0) -> bool:
    sock_path = directory / "monitor.sock"
    deadline = time.time() + timeout
    while time.time() < deadline and not sock_path.exists():
        time.sleep(0.1)
    if not sock_path.exists():
        return False
    try:
        with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as sock:
            sock.settimeout(3)
            sock.connect(str(sock_path))
            time.sleep(0.1)
            sock.recv(4096)
            sock.sendall((command + "\n").encode())
            time.sleep(0.15)
            sock.recv(4096)
            return True
    except OSError:
        return False


def refresh_state(instance_uuid: str) -> dict:
    directory = instance_dir(instance_uuid)
    state = read_json(directory / "state.json", {}) or {}
    pid = read_pid(directory)
    state["uuid"] = instance_uuid
    state["pid"] = pid or None
    if pid and pid_alive(pid):
        state["state"] = "running"
    elif state.get("state") in {"running", "provisioning"}:
        state["state"] = "stopped"
        state["pid"] = None
    state.setdefault("state", "unknown")
    state["updated_at"] = now()
    write_json(directory / "state.json", state)
    return state


def public_state(instance_uuid: str) -> dict:
    state = refresh_state(instance_uuid)
    directory = instance_dir(instance_uuid)
    config = read_json(directory / "config.json", {}) or {}
    vnc_password = ""
    try:
        vnc_password = (directory / "vnc.pass").read_text(encoding="utf-8").strip()
    except OSError:
        pass
    disk_file = directory / "disk.qcow2"
    payload = {
        **state,
        "name": state.get("name") or config.get("name"),
        "hostname": config.get("hostname"),
        "os": config.get("os", "linux"),
        "image": config.get("image"),
        "image_url": config.get("image_url"),
        "memory_mb": config.get("memory_mb"),
        "vcpu": config.get("vcpu"),
        "disk_gb": config.get("disk_gb"),
        "ssh_port": state.get("ssh_port") or config.get("ssh_port"),
        "rdp_port": state.get("rdp_port") or config.get("rdp_port"),
        "serial_port": state.get("serial_port") or config.get("serial_port"),
        "vnc_port": (5900 + int(state["vnc_display"])) if state.get("vnc_display") else None,
        "vnc_display": state.get("vnc_display"),
        "vnc_password": vnc_password,
        "accel": state.get("accel") or config.get("accel"),
        "autostart": bool(config.get("autostart")),
        "backup_count": backup_count(directory),
        "disk_bytes": disk_file.stat().st_size if disk_file.exists() else 0,
        "serial_tail": tail_text(directory / "serial.log", 65536),
        "error": state.get("error"),
    }

    if payload.get("state") == "running" and state.get("pid"):
        payload.update(process_metrics(int(state["pid"])))
        started = state.get("started_at")
        if isinstance(started, (int, float)):
            payload["uptime_seconds"] = max(0, now() - int(started))

    return payload


def list_instances() -> list[dict]:
    result = []
    if not INSTANCES.is_dir():
        return result
    for directory in sorted(INSTANCES.iterdir()):
        if directory.is_dir() and UUID_RE.match(directory.name):
            try:
                result.append(public_state(directory.name))
            except Exception as exc:  # noqa: BLE001
                log(f"could not read {directory.name}: {exc}")
    return result


def write_snapshot() -> None:
    try:
        write_json(CAPABILITIES, capabilities(), mode=0o640, group="www-data")
        write_json(SNAPSHOT, {"ok": True, "instances": list_instances(), "generated_at": now()},
                   mode=0o640, group="www-data")
    except Exception as exc:  # noqa: BLE001
        log(f"snapshot failed: {exc}")


def build_seed(directory: Path, config: dict, password: str, ssh_key: str) -> None:
    if config.get("os") == "windows":
        return

    cloud_dir = directory / "cloud-init"
    cloud_dir.mkdir(exist_ok=True)
    hostname = config["hostname"]
    user = str(config.get("username") or "venom")
    lines = [
        "#cloud-config",
        f"hostname: {json.dumps(hostname)}",
        "manage_etc_hosts: true",
        "users:",
        f"  - name: {user}",
        "    groups: [sudo]",
        "    shell: /bin/bash",
        "    sudo: ALL=(ALL) NOPASSWD:ALL",
        "    lock_passwd: false",
        "    ssh_authorized_keys:",
    ]
    if ssh_key:
        for key in ssh_key.splitlines():
            lines.append("      - " + json.dumps(key))
    lines += [
        "chpasswd:",
        "  expire: false",
        "  list: |",
        f"    {user}:{password}",
        "ssh_pwauth: true",
        "disable_root: false",
        "package_update: false",
        "runcmd:",
        "  - [ sh, -c, \"echo '" + user + " ALL=(ALL) NOPASSWD:ALL' > /etc/sudoers.d/90-venom\" ]",
        "  - [ sh, -c, \"chmod 0440 /etc/sudoers.d/90-venom\" ]",
        "  - [ systemctl, enable, --now, serial-getty@ttyS0.service ]",
    ]
    (cloud_dir / "user-data").write_text("\n".join(lines) + "\n", encoding="utf-8")
    (cloud_dir / "meta-data").write_text(
        "instance-id: " + config["uuid"] + "\nlocal-hostname: " + hostname + "\n",
        encoding="utf-8",
    )

    iso = directory / "seed.iso"
    maker = genisoimage()
    if not maker:
        raise RuntimeError("genisoimage/mkisofs is not installed on the node (apt-get install genisoimage)")
    name = Path(maker).name
    if name == "xorriso":
        cmd = [maker, "-as", "mkisofs", "-output", str(iso), "-volid", "cidata", "-joliet", "-rock",
               str(cloud_dir / "user-data"), str(cloud_dir / "meta-data")]
    else:
        cmd = [maker, "-output", str(iso), "-volid", "cidata", "-joliet", "-rock",
               str(cloud_dir / "user-data"), str(cloud_dir / "meta-data")]
    result = run(cmd, timeout=120)
    if result.returncode != 0 or not iso.exists():
        raise RuntimeError("cloud-init ISO creation failed: " + (result.stderr or result.stdout)[:500])


def free_nbd() -> str | None:
    if not Path("/dev/nbd0").exists() and shutil.which("modprobe"):
        # Many minimal VPS kernels ship the nbd module but do not load it.
        run(["modprobe", "nbd"], timeout=30)
    for index in range(16):
        device = f"/dev/nbd{index}"
        if not Path(device).exists():
            continue
        pid_file = Path(f"/sys/block/nbd{index}/pid")
        try:
            if pid_file.read_text(encoding="utf-8").strip():
                continue
        except OSError:
            pass
        return device
    return None


def root_partition_offset(raw_path: Path) -> int | None:
    """Find the largest Linux partition in a flattened disk image."""
    sfdisk = shutil.which("sfdisk")
    if not sfdisk:
        return None
    try:
        result = run([sfdisk, "--json", str(raw_path)], timeout=90)
        if result.returncode != 0:
            return None
        table = json.loads(result.stdout or "{}").get("partitiontable", {})
        candidates: list[tuple[int, int]] = []
        for part in table.get("partitions", []):
            start = int(part.get("start") or 0)
            size = int(part.get("size") or 0)
            if start > 0 and size > 0:
                candidates.append((size, start))
        if not candidates:
            return None
        return max(candidates)[1] * 512
    except (ValueError, TypeError, OSError, subprocess.SubprocessError):
        return None


def prepare_linux_disk_raw(directory: Path, config: dict, password: str, ssh_key: str) -> bool:
    """Inject guest config through a loop mount when qemu-nbd is unavailable.

    qemu-nbd needs /dev/nbd*, which is missing on many VPS kernels. Flattening
    the sparse qcow2 overlay and looping the root partition works with the
    ordinary loop driver and keeps SSH, hostname and password provisioning
    reliable on remote nodes.
    """
    raw_path = directory / "disk.raw.tmp"
    converted_path = directory / "disk.qcow2.tmp"
    disk_path = directory / "disk.qcow2"
    loop_device = ""
    mount_dir = directory / "guest-mnt"
    mounted = False
    injected = False
    try:
        result = run([
            qemu_img(), "convert", "-f", "qcow2", "-O", "raw",
            str(directory / "disk.qcow2"), str(raw_path),
        ], timeout=900)
        if result.returncode != 0 or not raw_path.exists():
            log("raw disk conversion failed: " + (result.stderr or result.stdout)[:300])
            return False
        offset = root_partition_offset(raw_path)
        if not offset:
            log("could not locate the guest root partition in the raw disk")
            return False
        result = run([
            "losetup", "--find", "--show", "--offset", str(offset), str(raw_path),
        ], timeout=60)
        loop_device = (result.stdout or "").strip()
        if result.returncode != 0 or not loop_device:
            log("losetup failed: " + (result.stderr or result.stdout)[:300])
            return False
        mount_dir.mkdir(exist_ok=True)
        if run(["mount", "-o", "rw", loop_device, str(mount_dir)], timeout=60).returncode != 0:
            log("could not loop-mount the guest root filesystem")
            return False
        mounted = True
        inject_guest_config(mount_dir, config, password, ssh_key)
        injected = True
    except Exception as exc:  # noqa: BLE001
        log(f"raw guest configuration failed: {exc}")
        return False
    finally:
        if mounted:
            run(["sync"], timeout=60)
            if run(["umount", str(mount_dir)], timeout=60).returncode != 0:
                run(["umount", "-l", str(mount_dir)], timeout=60)
        if loop_device:
            run(["losetup", "-d", loop_device], timeout=60)

    if injected and raw_path.exists():
        # The injected changes live in the flattened copy; write them
        # back before removing it, otherwise the qcow2 stays untouched.
        result = run([
            qemu_img(), "convert", "-f", "raw", "-O", "qcow2",
            str(raw_path), str(converted_path),
        ], timeout=900)
        if result.returncode == 0 and converted_path.exists():
            try:
                os.replace(converted_path, disk_path)
            except OSError as exc:
                raw_path.unlink(missing_ok=True)
                converted_path.unlink(missing_ok=True)
                log(f"could not replace the provisioned disk: {exc}")
                return False
        else:
            raw_path.unlink(missing_ok=True)
            converted_path.unlink(missing_ok=True)
            log("raw-to-qcow2 conversion failed: " + (result.stderr or result.stdout)[:300])
            return False
    raw_path.unlink(missing_ok=True)
    converted_path.unlink(missing_ok=True)
    return injected


def wait_for_partitions(device: str, timeout: int = 20) -> list[str]:
    name = device.rsplit("/", 1)[-1]
    deadline = time.time() + timeout
    while time.time() < deadline:
        found = sorted(f"/dev/{item.name}" for item in Path("/dev").glob(name + "p*"))
        if found:
            return found
        time.sleep(0.5)

    return []


def write_guest_file(root: Path, relative: str, content: str, mode: int = 0o644,
                     uid: int = 0, gid: int = 0) -> None:
    target = root / relative.lstrip("/")
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(content, encoding="utf-8")
    os.chmod(target, mode)
    try:
        os.chown(target, uid, gid)
    except OSError:
        pass


def guest_uid(root: Path, username: str) -> tuple[int, int]:
    try:
        for line in (root / "etc/passwd").read_text(encoding="utf-8").splitlines():
            parts = line.split(":")
            if len(parts) >= 4 and parts[0] == username:
                return int(parts[2]), int(parts[3])
    except (OSError, ValueError):
        pass

    return 1000, 1000


def guest_user_exists(root: Path, username: str) -> bool:
    try:
        return any(
            line.split(":", 1)[0] == username
            for line in (root / "etc/passwd").read_text(encoding="utf-8").splitlines()
        )
    except OSError:
        return False


def enable_unit(root: Path, unit: str, wants: str = "multi-user.target") -> None:
    unit_file = root / "lib/systemd/system" / unit
    if not unit_file.exists():
        unit_file = root / "usr/lib/systemd/system" / unit
    if not unit_file.exists():
        return
    link_dir = root / "etc/systemd/system" / f"{wants}.wants"
    link_dir.mkdir(parents=True, exist_ok=True)
    link = link_dir / unit
    target = "/" + str(unit_file.relative_to(root))
    try:
        if link.is_symlink() or link.exists():
            return
        link.symlink_to(target)
    except OSError:
        pass


def enable_serial_getty(root: Path, tty: str = "ttyS0") -> None:
    """Enable a login prompt on the emulated serial port (web terminal)."""
    unit_file = root / "lib/systemd/system/serial-getty@.service"
    if not unit_file.exists():
        unit_file = root / "usr/lib/systemd/system/serial-getty@.service"
    if not unit_file.exists():
        return
    link_dir = root / "etc/systemd/system/getty.target.wants"
    link_dir.mkdir(parents=True, exist_ok=True)
    link = link_dir / f"serial-getty@{tty}.service"
    target = "/" + str(unit_file.relative_to(root))
    try:
        if link.is_symlink() or link.exists():
            return
        link.symlink_to(target)
    except OSError:
        pass


def generate_guest_host_keys(root: Path) -> None:
    """Create SSH host keys inside the mounted guest if the image ships none.

    Cloud images are built without host keys and rely on `sshd-keygen@` or
    cloud-init to create them. That unit does not always run in time (or at
    all in minimal builds), which leaves sshd crash-looping. A chroot
    `ssh-keygen -A` works on most images; this host-side fallback covers the
    rest so SSH/SFTP is always available.
    """
    ssh_dir = root / "etc/ssh"
    ssh_dir.mkdir(parents=True, exist_ok=True)
    keygen = shutil.which("ssh-keygen")
    if not keygen:
        return
    for kind in ("rsa", "ecdsa", "ed25519"):
        target = ssh_dir / f"ssh_host_{kind}_key"
        if target.exists():
            continue
        args = [keygen, "-q", "-t", kind, "-N", "", "-f", str(target)]
        if kind == "rsa":
            args += ["-b", "3072"]
        result = run(args, timeout=60)
        if result.returncode != 0:
            log(f"guest host key {kind} failed: " + (result.stderr or result.stdout)[:300])
            continue
        try:
            os.chmod(target, 0o600)
        except OSError:
            pass


def inject_guest_config(root: Path, config: dict, password: str, ssh_key: str) -> None:
    """Configure a Linux guest image without depending on cloud-init.

    Debian and Ubuntu cloud images ship without SSH host keys and, in some
    builds, with cloud-init's target disabled, so sshd never starts. Writing
    the identity straight into the overlay makes every image bootable and
    reachable over SSH/SFTP regardless of cloud-init support.
    """
    username = str(config.get("username") or "venom")
    hostname = str(config.get("hostname") or "vps")

    write_guest_file(root, "etc/hostname", hostname + "\n")
    write_guest_file(
        root,
        "etc/hosts",
        "127.0.0.1 localhost\n127.0.1.1 " + hostname + "\n"
        "::1 localhost ip6-localhost ip6-loopback\n"
        "ff02::1 ip6-allnodes\nff02::2 ip6-allrouters\n",
    )

    # Make sure systemd starts sshd (and cloud-init, when present) on boot.
    enable_unit(root, "ssh.service")
    enable_unit(root, "sshd.service")
    enable_unit(root, "ssh.socket", wants="sockets.target")
    enable_unit(root, "cloud-init.target")
    enable_serial_getty(root, "ttyS0")

    sshd_dir = root / "etc/ssh/sshd_config.d"
    sshd_dir.mkdir(parents=True, exist_ok=True)
    write_guest_file(
        root,
        "etc/ssh/sshd_config.d/00-venom.conf",
        "PasswordAuthentication yes\nKbdInteractiveAuthentication yes\n"
        "PubkeyAuthentication yes\nPermitRootLogin no\nUsePAM yes\n",
    )
    try:
        cloud_dir = root / "etc/cloud/cloud.cfg.d"
        if (root / "etc/cloud").exists():
            cloud_dir.mkdir(parents=True, exist_ok=True)
            write_guest_file(
                root,
                "etc/cloud/cloud.cfg.d/99-venom.cfg",
                "datasource_list: [ NoCloud, None ]\n",
            )
    except OSError:
        pass
    try:
        sshd_config = (root / "etc/ssh/sshd_config").read_text(encoding="utf-8")
        if "sshd_config.d" not in sshd_config:
            with (root / "etc/ssh/sshd_config").open("a", encoding="utf-8") as handle:
                handle.write("\nInclude /etc/ssh/sshd_config.d/*.conf\n")
    except OSError:
        pass

    binds: list[Path] = []
    try:
        for source in ("/dev", "/proc", "/sys"):
            dest = root / source.lstrip("/")
            dest.mkdir(parents=True, exist_ok=True)
            if run(["mount", "--bind", source, str(dest)], timeout=30).returncode == 0:
                binds.append(dest)

        ssh_keygen = root / "usr/bin/ssh-keygen"
        if not ssh_keygen.exists():
            ssh_keygen = root / "bin/ssh-keygen"
        host_keys = sorted((root / "etc/ssh").glob("ssh_host_*_key"))
        if ssh_keygen.exists() and not host_keys:
            result = run(["chroot", str(root), "/" + str(ssh_keygen.relative_to(root)), "-A"], timeout=120)
            if result.returncode != 0:
                log("guest ssh-keygen failed: " + (result.stderr or result.stdout)[:300])
        generate_guest_host_keys(root)

        if not guest_user_exists(root, username):
            useradd = root / "usr/sbin/useradd"
            if not useradd.exists():
                useradd = root / "sbin/useradd"
            if useradd.exists():
                run(
                    ["chroot", str(root), "/" + str(useradd.relative_to(root)), "-m", "-s", "/bin/bash", username],
                    timeout=120,
                )

        chpasswd = root / "usr/sbin/chpasswd"
        if not chpasswd.exists():
            chpasswd = root / "sbin/chpasswd"
        if chpasswd.exists():
            run(
                ["chroot", str(root), "/" + str(chpasswd.relative_to(root))],
                timeout=60,
                input_text=f"{username}:{password}\n",
            )
    finally:
        for dest in reversed(binds):
            run(["umount", str(dest)], timeout=60)

    uid, gid = guest_uid(root, username)
    home = root / "home" / username
    home.mkdir(parents=True, exist_ok=True)
    try:
        os.chown(home, uid, gid)
    except OSError:
        pass

    if ssh_key:
        keys = "\n".join(key.strip() for key in ssh_key.splitlines() if key.strip()) + "\n"
        write_guest_file(root, f"home/{username}/.ssh/authorized_keys", keys, mode=0o600, uid=uid, gid=gid)
        try:
            os.chmod(root / f"home/{username}/.ssh", 0o700)
            os.chown(root / f"home/{username}/.ssh", uid, gid)
        except OSError:
            pass

    write_guest_file(
        root,
        "etc/sudoers.d/90-venom",
        f"{username} ALL=(ALL) NOPASSWD:ALL\n",
        mode=0o440,
    )


def prepare_linux_disk(directory: Path, config: dict, password: str, ssh_key: str) -> bool:
    """Mount the fresh overlay and inject guest credentials/host keys.

    Falls back to a loop-mounted raw copy on nodes without /dev/nbd so remote
    VPS guests always boot with the right hostname, user and SSH server.
    """
    if config.get("os") == "windows":
        return True
    nbd_binary = shutil.which("qemu-nbd")
    device = None if os.environ.get("VENOM_DISABLE_NBD") == "1" else (free_nbd() if nbd_binary else None)
    if not device:
        log("qemu-nbd/nbd device unavailable; using the raw loop fallback")
        return prepare_linux_disk_raw(directory, config, password, ssh_key)

    mount_dir = directory / "guest-mnt"
    mount_dir.mkdir(exist_ok=True)
    attached = False
    mounted = False
    success = False
    fallback = False
    try:
        result = run([nbd_binary, "--connect=" + device, "--format=qcow2", str(directory / "disk.qcow2")], timeout=60)
        if result.returncode != 0:
            log("qemu-nbd attach failed: " + (result.stderr or result.stdout)[:300])
            fallback = True
        else:
            attached = True

            candidates = wait_for_partitions(device)
            if not candidates:
                candidates = [device]
            for partition in candidates:
                if run(["mount", "-o", "rw", partition, str(mount_dir)], timeout=60).returncode != 0:
                    continue
                if (mount_dir / "etc/os-release").exists():
                    mounted = True
                    break
                run(["umount", str(mount_dir)], timeout=60)

            if not mounted:
                log("could not find the guest root filesystem via nbd; using the raw loop fallback")
                fallback = True
            else:
                inject_guest_config(mount_dir, config, password, ssh_key)
                success = True
    except Exception as exc:  # noqa: BLE001
        log(f"guest configuration failed: {exc}")
        fallback = True
    finally:
        if mounted:
            run(["sync"], timeout=60)
            if run(["umount", str(mount_dir)], timeout=60).returncode != 0:
                run(["umount", "-l", str(mount_dir)], timeout=60)
        if attached:
            run([nbd_binary, "--disconnect", device], timeout=60)
        try:
            mount_dir.rmdir()
        except OSError:
            pass
    if fallback and not success:
        return prepare_linux_disk_raw(directory, config, password, ssh_key)
    return success


def firmware_args(directory: Path) -> list[str]:
    for code_name in ("OVMF_CODE_4M.fd", "OVMF_CODE.fd"):
        for base in ("/usr/share/OVMF", "/usr/share/ovmf", "/usr/share/edk2/ovmf"):
            code = Path(base) / code_name
            if not code.is_file():
                continue
            for vars_name in ("OVMF_VARS_4M.fd", "OVMF_VARS.fd"):
                source = Path(base) / vars_name
                if source.is_file():
                    target = directory / "OVMF_VARS.fd"
                    if not target.exists():
                        shutil.copyfile(source, target)
                    return [
                        "-drive", f"if=pflash,format=raw,readonly=on,file={code}",
                        "-drive", f"if=pflash,format=raw,file={target}",
                    ]
    for bios in ("/usr/share/OVMF/OVMF.fd", "/usr/share/ovmf/OVMF.fd", "/usr/share/qemu/OVMF.fd"):
        if Path(bios).is_file():
            return ["-bios", bios]
    return []


def start_instance(instance_uuid: str) -> dict:
    directory = instance_dir(instance_uuid)
    config = instance_config(instance_uuid)
    pid = read_pid(directory)
    if pid and pid_alive(pid):
        return public_state(instance_uuid)

    disk = directory / "disk.qcow2"
    if not disk.exists():
        raise ValueError("disk image is missing; reinstall the instance")

    kvm = has_kvm()
    windows = config.get("os") == "windows"

    # Every Linux guest gets an interactive serial console. QEMU serves it on
    # loopback and the browser reaches it through websockify + nginx.
    if not windows and not config.get("serial_port"):
        used = set(reserved_resources()["ports"])
        serial_port = allocate_port(5600, 5699, used, "127.0.0.1")
        config["serial_port"] = serial_port
        write_json(directory / "config.json", config)
        state = read_json(directory / "state.json", {}) or {}
        state["serial_port"] = serial_port
        write_json(directory / "state.json", state)

    cmd = [
        qemu_binary(),
        "-name", "venom-" + instance_uuid[:8],
        "-machine", "q35,usb=on",
        "-smp", str(config["vcpu"]),
        "-m", str(config["memory_mb"]),
        "-display", "none",
        "-vnc", f"127.0.0.1:{config['vnc_display']},password=on",
        "-monitor", f"unix:{directory / 'monitor.sock'},server,nowait",
        "-pidfile", str(directory / "qemu.pid"),
        "-daemonize",
    ]

    if windows:
        cmd += [
            "-drive", f"file={disk},if=ide,cache=unsafe,discard=unmap",
            "-device", "usb-tablet",
            "-device", "e1000,netdev=net0",
            "-netdev", f"user,id=net0,hostfwd=tcp:127.0.0.1:{config['rdp_port']}-:3389",
        ]
        cmd += firmware_args(directory)
    else:
        seed = directory / "seed.iso"
        if not seed.exists():
            raise ValueError("cloud-init seed is missing; reinstall the instance")
        serial_log = directory / "serial.log"
        try:
            serial_log.write_text("", encoding="utf-8")
        except OSError:
            pass
        cmd += [
            "-drive", f"file={disk},if=virtio,cache=unsafe,discard=unmap",
            "-drive", f"file={seed},media=cdrom,readonly=on",
            "-device", "virtio-net-pci,netdev=net0",
            "-netdev", f"user,id=net0,hostfwd=tcp:127.0.0.1:{config['ssh_port']}-:22",
            "-chardev",
            (
                f"socket,id=venomser0,host=127.0.0.1,port={config['serial_port']},"
                f"server=on,wait=off,nodelay=on,logfile={serial_log},logappend=on"
            ),
            "-serial", "chardev:venomser0",
        ]

    if kvm:
        cmd += ["-enable-kvm", "-cpu", "host"]
    else:
        cmd += ["-accel", "tcg,thread=multi", "-cpu", "max"]

    result = run(cmd, timeout=120)
    if result.returncode != 0:
        raise RuntimeError("qemu failed to start: " + (result.stderr or result.stdout)[:800])

    for _ in range(30):
        if read_pid(directory):
            break
        time.sleep(0.2)

    password = ""
    try:
        password = (directory / "vnc.pass").read_text(encoding="utf-8").strip()
    except OSError:
        pass
    if password:
        monitor_command(directory, "change vnc password " + password)

    # Re-add the temporary host forward used by a manual port-forward tunnel so
    # the public endpoint keeps working across a VM restart.
    tunnel = read_json(tunnel_file(directory), {}) or {}
    try:
        guest_port = int(tunnel.get("guest_port") or 0)
        forward_port = int(tunnel.get("forward_port") or 0)
    except (TypeError, ValueError):
        guest_port = forward_port = 0
    managed = {int(config.get("ssh_port") or 0), int(config.get("rdp_port") or 0)}
    if guest_port and forward_port and forward_port not in managed:
        monitor_command(directory, f"hostfwd_add net0 tcp:127.0.0.1:{forward_port}-:{guest_port}")

    state = read_json(directory / "state.json", {}) or {}
    state.update({
        "uuid": instance_uuid,
        "state": "running",
        "pid": read_pid(directory),
        "accel": "kvm" if kvm else "tcg",
        "started_at": now(),
        "error": None,
        "updated_at": now(),
    })
    write_json(directory / "state.json", state)
    return public_state(instance_uuid)


def stop_instance(instance_uuid: str, force: bool = False) -> dict:
    directory = instance_dir(instance_uuid)
    pid = read_pid(directory)
    if not pid or not pid_alive(pid):
        state = read_json(directory / "state.json", {}) or {}
        state.update({"state": "stopped", "pid": None, "updated_at": now()})
        write_json(directory / "state.json", state)
        return public_state(instance_uuid)

    if not force:
        monitor_command(directory, "system_powerdown")
        for _ in range(40):
            if not pid_alive(pid):
                break
            time.sleep(0.5)

    if pid_alive(pid):
        try:
            os.kill(pid, 15)
        except OSError:
            pass
        for _ in range(10):
            if not pid_alive(pid):
                break
            time.sleep(0.5)
    if pid_alive(pid):
        try:
            os.kill(pid, 9)
        except OSError:
            pass
        time.sleep(0.5)

    for path in (directory / "qemu.pid", directory / "monitor.sock"):
        path.unlink(missing_ok=True)
    try:
        if (read_json(tunnel_file(directory), {}) or {}).get("pid"):
            tunnel_stop(instance_uuid)
    except Exception as exc:  # noqa: BLE001
        log(f"could not stop tunnel for {instance_uuid[:8]}: {exc}")
    state = read_json(directory / "state.json", {}) or {}
    state.update({"state": "stopped", "pid": None, "updated_at": now()})
    write_json(directory / "state.json", state)
    return public_state(instance_uuid)


def reboot_instance(instance_uuid: str) -> dict:
    directory = instance_dir(instance_uuid)
    pid = read_pid(directory)
    if not pid or not pid_alive(pid):
        return start_instance(instance_uuid)
    if not monitor_command(directory, "system_reset"):
        stop_instance(instance_uuid)
        return start_instance(instance_uuid)
    state = read_json(directory / "state.json", {}) or {}
    state.update({"state": "running", "error": None, "updated_at": now()})
    write_json(directory / "state.json", state)
    return public_state(instance_uuid)


def destroy_instance(instance_uuid: str) -> dict:
    directory = instance_dir(instance_uuid)
    if not directory.exists():
        raise ValueError("instance not found")
    try:
        stop_instance(instance_uuid, force=True)
    except Exception:  # noqa: BLE001
        pass
    shutil.rmtree(directory, ignore_errors=True)
    return {"uuid": instance_uuid, "destroyed": True}


def reinstall_instance(instance_uuid: str, op_id: str, payload: dict | None = None) -> dict:
    payload = payload or {}
    directory = instance_dir(instance_uuid)
    config = instance_config(instance_uuid)
    password = secrets.token_urlsafe(15)

    image = str(payload.get("image") or config.get("image") or "").strip().lower()
    image_url = str(payload.get("image_url") or "").strip() or config.get("image_url")
    if image != config.get("image"):
        if image not in IMAGES_CATALOG:
            if not image_url:
                raise ValueError("unknown operating system image")
            IMAGES_CATALOG[image] = {"os": str(payload.get("os") or "windows"), "label": "Custom image", "url": image_url}
        config["image"] = image
        config["os"] = IMAGES_CATALOG[image].get("os", "linux")
        config["image_url"] = image_url
        config["updated_at"] = now()
        write_json(directory / "config.json", config)
        log(f"reinstall image for {instance_uuid}: {image}")
    ssh_key = ""
    try:
        user_data = (directory / "cloud-init" / "user-data").read_text(encoding="utf-8")
        for line in user_data.splitlines():
            stripped = line.strip()
            if stripped.startswith('- "ssh-') or stripped.startswith('- "ecdsa-'):
                ssh_key = json.loads(stripped[2:])
                break
    except OSError:
        pass

    stop_instance(instance_uuid, force=True)
    for name in ("disk.qcow2", "seed.iso", "serial.log"):
        (directory / name).unlink(missing_ok=True)

    op_update(op_id, message="Preparing the base image")
    base = ensure_base_image(config["image"], config.get("image_url"))
    op_update(op_id, message="Creating a fresh disk")
    result = run([
        qemu_img(), "create", "-f", "qcow2", "-F", "qcow2",
        "-b", str(base), str(directory / "disk.qcow2"), f"{config['disk_gb']}G",
    ], timeout=300)
    if result.returncode != 0:
        raise RuntimeError("qemu-img create failed: " + (result.stderr or result.stdout)[:500])
    build_seed(directory, config, password, ssh_key)
    if config.get("os") == "linux":
        op_update(op_id, message="Writing guest credentials and SSH host keys")
        if not prepare_linux_disk(directory, config, password, ssh_key):
            raise RuntimeError("could not inject guest credentials/hostname into the disk image")
        write_credentials(directory, str(config.get("username") or "venom"), password)
    op_update(op_id, message="Starting QEMU")
    start_instance(instance_uuid)
    return {"uuid": instance_uuid, "password": password}


def create_instance(payload: dict, op_id: str) -> dict:
    instance_uuid = str(payload.get("uuid", "")).strip().lower()
    if not UUID_RE.match(instance_uuid):
        raise ValueError("invalid uuid")
    directory = instance_dir(instance_uuid)
    if directory.exists():
        raise ValueError("instance already exists")

    name = str(payload.get("name", "")).strip()
    if not NAME_RE.match(name):
        raise ValueError("invalid name; use 1-64 letters, numbers, spaces, dot, dash or underscore")
    hostname = str(payload.get("hostname", "") or ("vps-" + instance_uuid[:8])).strip().lower()
    if not HOSTNAME_RE.match(hostname):
        raise ValueError("invalid hostname")

    memory = int(payload.get("memory_mb", 1024))
    vcpu = int(payload.get("vcpu", 1))
    disk_gb = int(payload.get("disk_gb", 20))
    caps = capabilities()
    max_memory = max(256, int(caps["memory_mb"] * 0.85))
    if memory < 256 or memory > max_memory:
        raise ValueError(f"memory_mb must be between 256 and {max_memory}")
    if vcpu < 1 or vcpu > max(1, caps["cpus"]):
        raise ValueError(f"vcpu must be between 1 and {caps['cpus']}")
    if disk_gb < 5 or disk_gb > 500:
        raise ValueError("disk_gb must be between 5 and 500")
    if disk_free_gb() < disk_gb + 2:
        raise ValueError("not enough free disk space on the node")

    os_kind = str(payload.get("os", "linux")).strip().lower()
    if os_kind not in {"linux", "windows"}:
        raise ValueError("os must be linux or windows")
    if os_kind == "windows":
        if memory < 2048:
            raise ValueError("Windows needs at least 2048 MB of RAM")
        if disk_gb < 32:
            raise ValueError("Windows needs at least 32 GB of disk")

    image = str(payload.get("image", "debian-12")).strip().lower()
    image_url = str(payload.get("image_url", "") or "").strip() or None
    if not KEY_RE.match(image):
        raise ValueError("invalid image key")

    if image not in IMAGES_CATALOG:
        if not image_url:
            raise ValueError("unknown image")
        # Admin-added catalogue entry: download it under a stable custom key.
        cache_key = "custom-" + hashlib.sha256((image + "|" + image_url).encode()).hexdigest()[:12]
        IMAGES_CATALOG[cache_key] = {
            "os": os_kind,
            "label": "Custom Windows" if os_kind == "windows" else "Custom Linux",
            "url": image_url,
        }
        image = cache_key
    elif os_kind == "windows":
        if not image_url and not IMAGES_CATALOG[image].get("url"):
            raise ValueError("Windows needs an image_url to a qcow2 (or .zip/.7z containing one)")
        if image_url:
            cache_key = "custom-" + hashlib.sha256((image + "|" + image_url).encode()).hexdigest()[:12]
            IMAGES_CATALOG.setdefault(cache_key, {"os": "windows", "label": "Windows (custom)", "url": image_url})
            image = cache_key
    elif IMAGES_CATALOG[image].get("os") != "linux":
        raise ValueError("selected image is not a Linux image")
    elif image_url:
        # A built-in Linux key with an overriding URL: keep the override cached.
        cache_key = "custom-" + hashlib.sha256((image + "|" + image_url).encode()).hexdigest()[:12]
        IMAGES_CATALOG.setdefault(cache_key, {
            "os": "linux",
            "label": IMAGES_CATALOG[image].get("label", "Linux") + " (custom)",
            "url": image_url,
        })
        image = cache_key

    ssh_key = str(payload.get("ssh_key", "") or "").strip()
    if ssh_key and os_kind == "linux":
        lines = [line.strip() for line in ssh_key.splitlines() if line.strip()]
        if len(lines) > 5 or any(not re.match(r"^(ssh|ecdsa|sk-ssh|sk-ecdsa)-", line) for line in lines):
            raise ValueError("invalid SSH public key")
        ssh_key = "\n".join(lines)

    password = str(payload.get("password", "") or "").strip()
    if password:
        if len(password) > 128 or "\n" in password or ":" in password:
            raise ValueError("password must be <=128 chars and cannot contain ':' or newlines")
    else:
        password = secrets.token_urlsafe(15)

    username = str(payload.get("username") or "venom").strip().lower()
    if not re.match(r"^[a-z_][a-z0-9_-]{0,31}$", username) or username in {
        "root", "bin", "daemon", "sys", "sync", "games", "man", "lp", "mail", "news", "uucp",
        "proxy", "www-data", "backup", "list", "irc", "gnats", "nobody", "messagebus", "sshd",
    }:
        raise ValueError("invalid or reserved SSH username")

    with CREATE_LOCK:
        reserved = reserved_resources()
        if reserved["memory"] + memory > max_memory:
            raise ValueError("not enough memory on the node for this VM")
        if reserved["vcpu"] + vcpu > max(1, caps["cpus"]):
            raise ValueError("not enough CPU cores on the node for this VM")

        used_ports = set(reserved["ports"])
        ssh_port = allocate_port(2200, 2299, used_ports)
        rdp_port = allocate_port(33890, 33989, used_ports) if os_kind == "windows" else None
        serial_port = allocate_port(5600, 5699, used_ports, "127.0.0.1")

        vnc_display = 10
        while vnc_display < 99 and (
            vnc_display in reserved["displays"] or not port_free(5900 + vnc_display, "127.0.0.1")
        ):
            vnc_display += 1
        if vnc_display >= 99:
            raise RuntimeError("no free VNC display")

        vnc_password = secrets.token_urlsafe(9)
        config = {
            "uuid": instance_uuid,
            "name": name,
            "hostname": hostname,
            "username": username,
            "os": os_kind,
            "image": image,
            "image_url": image_url,
            "memory_mb": memory,
            "vcpu": vcpu,
            "disk_gb": disk_gb,
            "ssh_port": ssh_port,
            "rdp_port": rdp_port,
            "serial_port": serial_port,
            "vnc_display": vnc_display,
            "accel": "kvm" if caps["kvm"] else "tcg",
            "autostart": False,
            "created_at": now(),
        }

        directory.mkdir(parents=True, exist_ok=False)
        write_json(directory / "config.json", config)
        (directory / "vnc.pass").write_text(vnc_password + "\n", encoding="utf-8")
        os.chmod(directory / "vnc.pass", 0o600)
        write_json(directory / "state.json", {
            "uuid": instance_uuid,
            "name": name,
            "state": "provisioning",
            "memory_mb": memory,
            "vcpu": vcpu,
            "disk_gb": disk_gb,
            "image": image,
            "os": os_kind,
            "ssh_port": ssh_port,
            "rdp_port": rdp_port,
            "serial_port": serial_port,
            "vnc_display": vnc_display,
            "accel": config["accel"],
            "created_at": config["created_at"],
            "updated_at": now(),
            "error": None,
        })

    try:
        op_update(op_id, message="Preparing the base image (this can take a while)")
        base = ensure_base_image(image, image_url)
        op_update(op_id, message="Creating the qcow2 overlay")
        result = run([
            qemu_img(), "create", "-f", "qcow2", "-F", "qcow2",
            "-b", str(base), str(directory / "disk.qcow2"), f"{disk_gb}G",
        ], timeout=300)
        if result.returncode != 0:
            raise RuntimeError("qemu-img create failed: " + (result.stderr or result.stdout)[:500])

        if os_kind == "linux":
            op_update(op_id, message="Writing guest credentials and SSH host keys")
            if not prepare_linux_disk(directory, config, password, ssh_key):
                raise RuntimeError("could not inject guest credentials/hostname into the disk image")
            op_update(op_id, message="Building the cloud-init seed")
            build_seed(directory, config, password, ssh_key)
            write_credentials(directory, str(config.get("username") or "venom"), password)

        op_update(op_id, message="Starting QEMU")
        start_instance(instance_uuid)
        op_update(op_id, message="VM started")
        return {
            "uuid": instance_uuid,
            "password": password,
            "vnc_password": vnc_password,
            "ssh_port": ssh_port,
            "rdp_port": rdp_port,
            "serial_port": serial_port,
            "vnc_port": 5900 + vnc_display,
            "accel": config["accel"],
        }
    except Exception:
        state = read_json(directory / "state.json", {}) or {}
        state.update({"state": "error", "error": "provisioning failed", "updated_at": now()})
        write_json(directory / "state.json", state)
        raise


# ---------------------------------------------------------------------------
# public tunnels / manual port forwarding (Pinggy, localhost.run)
# ---------------------------------------------------------------------------

TUNNEL_RE = re.compile(r"tcp://([A-Za-z0-9._-]+):(\d+)")
TUNNEL_URL_RE = re.compile(r"https?://([A-Za-z0-9.-]+)(?::(\d+))?")
TUNNEL_TTL = 3600
TUNNEL_PROVIDERS = ("pinggy", "localhost.run")
TUNNEL_FORWARD_RANGE = (5700, 5899)
TUNNEL_LOG_LINES = 60


def tunnel_file(directory: Path) -> Path:
    return directory / "tunnel.json"


def tunnel_used_ports() -> set[int]:
    """Ports already used by QEMU forwards or by stored tunnel records."""
    used = set(reserved_resources()["ports"])
    if INSTANCES.is_dir():
        for directory in INSTANCES.iterdir():
            if not directory.is_dir():
                continue
            data = read_json(tunnel_file(directory), {}) or {}
            try:
                if data.get("forward_port"):
                    used.add(int(data["forward_port"]))
            except (TypeError, ValueError):
                pass
    return used


def tunnel_log_tail(directory: Path, lines: int = TUNNEL_LOG_LINES) -> str:
    path = directory / "tunnel.log"
    try:
        content = path.read_text(encoding="utf-8", errors="replace")
    except OSError:
        return ""
    rows = [row for row in content.replace("\r", "").split("\n") if row.strip()]
    return "\n".join(rows[-lines:])


def tunnel_status(instance_uuid: str) -> dict:
    directory = instance_dir(instance_uuid)
    config = instance_config(instance_uuid)
    data = read_json(tunnel_file(directory), {}) or {}
    pid = int(data.get("pid") or 0)
    started = int(data.get("started_at") or 0)
    expires = started + TUNNEL_TTL if started else 0
    alive = pid_alive(pid)
    active = alive and bool(data.get("url")) and (expires == 0 or expires > now())
    if alive and not active and expires and expires <= now():
        try:
            os.killpg(os.getpgid(pid), signal.SIGTERM)
        except OSError:
            pass
    status = "active" if active else ("expired" if data.get("url") and expires and expires <= now() else "stopped")
    protocol = str(data.get("protocol") or ("rdp" if config.get("os") == "windows" else "ssh"))
    default_port = config.get("rdp_port") if protocol == "rdp" else config.get("ssh_port")
    guest_port = int(data.get("guest_port") or 22 if protocol == "ssh" else data.get("guest_port") or 3389)
    forward_port = int(data.get("forward_port") or 0)
    return {
        "uuid": instance_uuid,
        "active": active,
        "status": status,
        "url": data.get("url") if active else None,
        "host": data.get("host") if active else None,
        "port": data.get("port") if active else None,
        "ssh_port": config.get("ssh_port"),
        "rdp_port": config.get("rdp_port"),
        "protocol": protocol,
        "mode": str(data.get("mode") or "tcp"),
        "provider": str(data.get("provider") or "pinggy"),
        "guest_port": guest_port,
        "target_port": int(data.get("target_port") or default_port or 0),
        "forward_port": forward_port,
        "started_at": started or None,
        "expires_at": expires or None,
        "remaining_seconds": max(0, expires - now()) if active else 0,
        "log": tunnel_log_tail(directory),
    }


def tunnel_stop(instance_uuid: str) -> dict:
    directory = instance_dir(instance_uuid)
    data = read_json(tunnel_file(directory), {}) or {}
    pid = int(data.get("pid") or 0)
    if pid > 0 and pid_alive(pid):
        try:
            os.killpg(os.getpgid(pid), signal.SIGTERM)
        except OSError:
            try:
                os.kill(pid, signal.SIGTERM)
            except OSError:
                pass
        deadline = time.time() + 5
        while time.time() < deadline and pid_alive(pid):
            time.sleep(0.2)
        if pid_alive(pid):
            try:
                os.killpg(os.getpgid(pid), signal.SIGKILL)
            except OSError:
                pass

    # Remove the extra QEMU host forward that only existed for this tunnel.
    config = instance_config(instance_uuid)
    forward_port = int(data.get("forward_port") or 0)
    managed = {int(config.get("ssh_port") or 0), int(config.get("rdp_port") or 0)}
    if forward_port and forward_port not in managed and instance_running(instance_uuid):
        monitor_command(directory, f"hostfwd_remove net0 tcp:127.0.0.1:{forward_port}")

    data.update({"pid": 0, "url": None, "host": None, "port": None, "stopped_at": now()})
    write_json(tunnel_file(directory), data, mode=0o600)
    return tunnel_status(instance_uuid)


def tunnel_command(provider: str, mode: str, target_port: int) -> list[str]:
    ssh_bin = shutil.which("ssh") or "/usr/bin/ssh"
    base = [
        ssh_bin, "-p", "443",
        "-o", "StrictHostKeyChecking=no",
        "-o", "UserKnownHostsFile=/dev/null",
        "-o", "ExitOnForwardFailure=yes",
        "-o", "ServerAliveInterval=30",
        "-o", "ServerAliveCountMax=3",
    ]
    if provider == "localhost.run":
        return base + ["-R", f"80:127.0.0.1:{target_port}", "nokey@localhost.run"]
    if mode == "http":
        return base + ["-R", f"0:127.0.0.1:{target_port}", "http@free.pinggy.io"]
    return base + ["-R", f"0:127.0.0.1:{target_port}", "tcp@free.pinggy.io"]


def tunnel_start(instance_uuid: str, payload: dict | None = None) -> dict:
    payload = payload or {}
    directory = instance_dir(instance_uuid)
    state = refresh_state(instance_uuid)
    if state.get("state") != "running":
        raise ValueError("start the VPS before opening a public tunnel")
    current = tunnel_status(instance_uuid)
    if current.get("active"):
        return current

    config = instance_config(instance_uuid)
    default_protocol = "rdp" if config.get("os") == "windows" else "ssh"
    try:
        guest_port = int(payload.get("guest_port") or (3389 if default_protocol == "rdp" else 22))
    except (TypeError, ValueError):
        raise ValueError("the guest port must be a number between 1 and 65535")
    if guest_port < 1 or guest_port > 65535:
        raise ValueError("the guest port must be a number between 1 and 65535")

    provider = str(payload.get("provider") or "pinggy").strip().lower()
    if provider not in TUNNEL_PROVIDERS:
        raise ValueError("choose a supported tunnel provider")
    mode = str(payload.get("mode") or "tcp").strip().lower()
    if mode not in {"tcp", "http"}:
        raise ValueError("choose tcp or http tunnel mode")
    if provider == "localhost.run":
        mode = "http"

    # Use the existing QEMU forward for SSH/RDP when possible, otherwise add a
    # temporary host forward for the requested guest port.
    ssh_port = int(config.get("ssh_port") or 0)
    rdp_port = int(config.get("rdp_port") or 0)
    managed_port = 0
    if guest_port == 22 and ssh_port:
        managed_port = ssh_port
    elif guest_port == 3389 and rdp_port:
        managed_port = rdp_port

    forward_port = managed_port
    if not forward_port:
        forward_port = allocate_port(
            TUNNEL_FORWARD_RANGE[0], TUNNEL_FORWARD_RANGE[1], tunnel_used_ports(), "127.0.0.1"
        )
        if not monitor_command(directory, f"hostfwd_add net0 tcp:127.0.0.1:{forward_port}-:{guest_port}"):
            raise RuntimeError("could not add the port forward inside the virtual machine")

    # A tunnel to a guest service that is not listening only produces a dead
    # public URL and "connection timeout" for the user. Fail with a clear
    # reason instead of advertising a broken forward.
    try:
        with socket.create_connection(("127.0.0.1", forward_port), timeout=6):
            pass
    except OSError:
        if not managed_port and instance_running(instance_uuid):
            monitor_command(directory, f"hostfwd_remove net0 tcp:127.0.0.1:{forward_port}")
        service = "RDP" if guest_port == 3389 else ("SSH" if guest_port == 22 else "service")
        raise RuntimeError(
            f"the guest {service} service is not listening on port {guest_port}; "
            "start it inside the VPS (or reinstall the VPS) before opening a tunnel"
        )

    ssh_bin = shutil.which("ssh") or "/usr/bin/ssh"
    log_path = directory / "tunnel.log"
    log_path.write_text("", encoding="utf-8")
    handle = log_path.open("ab", buffering=0)
    try:
        process = subprocess.Popen(
            tunnel_command(provider, mode, forward_port),
            stdin=subprocess.DEVNULL,
            stdout=handle,
            stderr=subprocess.STDOUT,
            start_new_session=True,
            close_fds=True,
        )
    except OSError as exc:
        handle.close()
        raise RuntimeError("could not start the tunnel client: " + str(exc)) from exc

    url = None
    host = None
    port = None
    deadline = time.time() + 40
    while time.time() < deadline:
        try:
            text = log_path.read_text(encoding="utf-8", errors="replace")
        except OSError:
            text = ""
        if mode == "tcp" and provider == "pinggy":
            match = TUNNEL_RE.search(text)
            if match:
                host = match.group(1)
                port = int(match.group(2))
                url = f"tcp://{host}:{port}"
                break
        url_match = TUNNEL_URL_RE.search(text)
        if url_match:
            candidate = url_match.group(1).lower()
            if candidate.endswith((".pinggy.link", ".pinggy.io", ".lhr.life", ".localhost.run")):
                host = candidate
                port = int(url_match.group(2)) if url_match.group(2) else (443 if mode == "http" else 80)
                url = f"https://{host}" + (f":{url_match.group(2)}" if url_match.group(2) else "")
                break
        if process.poll() is not None:
            break
        time.sleep(0.4)
    handle.close()

    if url is None:
        if process.poll() is None:
            try:
                os.killpg(os.getpgid(process.pid), signal.SIGTERM)
            except OSError:
                pass
        if forward_port and not managed_port and instance_running(instance_uuid):
            monitor_command(directory, f"hostfwd_remove net0 tcp:127.0.0.1:{forward_port}")
        tail = tunnel_log_tail(directory, 8)
        raise RuntimeError("could not allocate a public tunnel: " + (tail or "no response from the provider"))

    data = {
        "uuid": instance_uuid,
        "pid": process.pid,
        "url": url,
        "host": host,
        "port": port,
        "ssh_port": config.get("ssh_port"),
        "rdp_port": config.get("rdp_port"),
        "protocol": default_protocol,
        "mode": mode,
        "provider": provider,
        "guest_port": guest_port,
        "forward_port": forward_port,
        "target_port": forward_port,
        "started_at": now(),
        "status": "active",
    }
    write_json(tunnel_file(directory), data, mode=0o600)
    log(f"tunnel {instance_uuid[:8]} {provider}/{mode} guest:{guest_port} -> {url}")
    return tunnel_status(instance_uuid)


# ---------------------------------------------------------------------------
# request watcher
# ---------------------------------------------------------------------------


def dispatch(data: dict, op_id: str) -> tuple[str, dict]:
    action = str(data.get("action", "")).strip()
    payload = data.get("payload") if isinstance(data.get("payload"), dict) else {}

    if action == "create":
        return "create", create_instance(payload, op_id)
    if action in {"start", "stop", "reboot", "destroy", "reinstall"}:
        instance_uuid = str(payload.get("uuid", "")).strip().lower()
        if not UUID_RE.match(instance_uuid):
            raise ValueError("invalid instance uuid")
        if action == "start":
            return action, start_instance(instance_uuid)
        if action == "stop":
            return action, stop_instance(instance_uuid)
        if action == "reboot":
            return action, reboot_instance(instance_uuid)
        if action == "destroy":
            return action, destroy_instance(instance_uuid)
        return action, reinstall_instance(instance_uuid, op_id, payload)
    if action in {"credentials", "backup_list", "backup_create", "backup_restore", "backup_delete",
                  "set_autostart", "update_config", "tunnel_status", "tunnel_start", "tunnel_stop"}:
        instance_uuid = str(payload.get("uuid", "")).strip().lower()
        if not UUID_RE.match(instance_uuid):
            raise ValueError("invalid instance uuid")
        if action == "tunnel_status":
            return action, tunnel_status(instance_uuid)
        if action == "tunnel_start":
            return action, tunnel_start(instance_uuid, payload)
        if action == "tunnel_stop":
            return action, tunnel_stop(instance_uuid)
        if action == "update_config":
            return action, update_instance_config(instance_uuid, payload)
        if action == "credentials":
            return action, instance_credentials(instance_uuid)
        if action == "backup_list":
            return action, {"uuid": instance_uuid, "backups": backup_list(instance_uuid)}
        if action == "backup_create":
            label = str(payload.get("label", "") or "")
            return action, backup_create(instance_uuid, op_id, label)
        if action == "backup_restore":
            backup_id = str(payload.get("backup", "") or "").strip().lower()
            return action, backup_restore(instance_uuid, backup_id, op_id)
        if action == "backup_delete":
            backup_id = str(payload.get("backup", "") or "").strip().lower()
            return action, backup_delete(instance_uuid, backup_id)
        return action, set_autostart(instance_uuid, bool(payload.get("enabled", False)))
    if action == "pull_image":
        key = str(payload.get("image", "")).strip().lower()
        url = str(payload.get("image_url", "") or "").strip() or None
        if not KEY_RE.match(key):
            raise ValueError("invalid image key")
        if key not in IMAGES_CATALOG:
            if not url:
                raise ValueError("unknown image and no image_url supplied")
            IMAGES_CATALOG[key] = {"os": "windows", "label": "Custom image", "url": url}
        ensure_base_image(key, url)
        return action, {"image": key, "cached": True}
    raise ValueError("unknown action")


def handle_request(path: Path) -> None:
    data = read_json(path)
    if not isinstance(data, dict):
        path.unlink(missing_ok=True)
        return
    op_id = str(data.get("id", "")).strip()
    if not re.match(r"^[a-f0-9]{16,64}$", op_id):
        path.unlink(missing_ok=True)
        return

    # Provisioning is serialised so a burst of create requests cannot exhaust
    # the host. Queued files stay on disk and the panel reports their position.
    is_create = data.get("action") == "create"
    if is_create and not CREATE_LOCK.acquire(blocking=False):
        return

    try:
        path.unlink(missing_ok=True)
        op_update(op_id, action=data.get("action"), state="running", ok=None, message="Working", error=None)

        try:
            result_action, result = dispatch(data, op_id)
            op_update(
                op_id,
                action=result_action,
                state="done",
                ok=True,
                message="Completed",
                result=result,
                error=None,
            )
        except Exception as exc:  # noqa: BLE001
            log(f"request {op_id} ({data.get('action')}) failed: {exc}")
            op_update(op_id, state="failed", ok=False, message=str(exc)[:2000], error=str(exc)[:2000])
    finally:
        if is_create:
            CREATE_LOCK.release()
        try:
            write_snapshot()
        except Exception:  # noqa: BLE001
            pass


def watcher() -> None:
    log(f"venom-vpsd {VERSION} watching {REQUESTS}")
    last_snapshot = 0.0
    while True:
        try:
            if time.time() - last_snapshot > 5:
                write_snapshot()
                last_snapshot = time.time()

            if REQUESTS.is_dir():
                for path in sorted(REQUESTS.glob("*.json")):
                    if not path.is_file():
                        continue
                    thread = threading.Thread(target=handle_request, args=(path,), daemon=True)
                    thread.start()
                    THREADS.append(thread)
                    THREADS[:] = [item for item in THREADS if item.is_alive()]

            purge_old()
        except Exception as exc:  # noqa: BLE001
            log(f"watcher error: {exc}")
        time.sleep(0.5)


def purge_old() -> None:
    cutoff = now() - 86400
    if STATUS.is_dir():
        for path in STATUS.glob("*.json"):
            try:
                if path.stat().st_mtime < cutoff:
                    path.unlink(missing_ok=True)
            except OSError:
                pass

    # Browser console tickets are single-connection routing entries. They are
    # only useful for a few minutes; drop the ones the panel never consumed.
    cutoff = now() - 300
    if VNC_TOKENS.is_dir():
        for path in VNC_TOKENS.glob("*.cfg"):
            try:
                if path.stat().st_mtime < cutoff:
                    path.unlink(missing_ok=True)
            except OSError:
                pass


# ---------------------------------------------------------------------------
# node API (used by the panel for remote nodes)
# ---------------------------------------------------------------------------

_CPU_LOCK = threading.Lock()
_CPU_SAMPLE: dict = {"at": 0.0, "total": 0, "idle": 0}


def _cpu_totals() -> tuple[int, int]:
    try:
        with open("/proc/stat", "r", encoding="utf-8") as handle:
            parts = handle.readline().split()
        values = [int(value) for value in parts[1:]]
        idle = values[3] + (values[4] if len(values) > 4 else 0)
        return sum(values), idle
    except (OSError, ValueError, IndexError):
        return 0, 0


def node_metrics() -> dict:
    """Live host CPU/RAM/disk snapshot for the panel monitor."""
    total, idle = _cpu_totals()
    with _CPU_LOCK:
        previous = dict(_CPU_SAMPLE)
        if previous["total"] and total >= previous["total"]:
            delta_total = total - previous["total"]
            delta_idle = idle - previous["idle"]
            percent = round(max(0.0, min(100.0, (1 - (delta_idle / delta_total)) * 100)), 2) if delta_total else 0.0
        else:
            percent = 0.0
        _CPU_SAMPLE.update({"at": time.time(), "total": total, "idle": idle})

    memory = {}
    try:
        for line in Path("/proc/meminfo").read_text(encoding="utf-8").splitlines():
            key, _, value = line.partition(":")
            if value:
                memory[key.strip()] = int(value.strip().split()[0]) * 1024
    except (OSError, ValueError, IndexError):
        pass

    total_memory = memory.get("MemTotal", 0)
    available = memory.get("MemAvailable", memory.get("MemFree", 0))
    used = max(0, total_memory - available)

    try:
        usage = shutil.disk_usage("/")
        disk_total, disk_used, disk_free = usage.total, usage.used, usage.free
    except OSError:
        disk_total = disk_used = disk_free = 0

    try:
        load = [round(value, 2) for value in os.getloadavg()]
    except OSError:
        load = [0.0, 0.0, 0.0]

    try:
        uptime = int(float(Path("/proc/uptime").read_text(encoding="utf-8").split()[0]))
    except (OSError, ValueError, IndexError):
        uptime = 0

    return {
        "timestamp": now(),
        "hostname": socket.gethostname(),
        "cpu": {
            "percent": percent,
            "count": host_cpus(),
            "load": {"one": load[0], "five": load[1], "fifteen": load[2]},
        },
        "memory": {
            "total_bytes": total_memory,
            "used_bytes": used,
            "available_bytes": available,
            "percent": round((used / total_memory) * 100, 2) if total_memory else 0.0,
            "swap_total_bytes": memory.get("SwapTotal", 0),
            "swap_used_bytes": max(0, memory.get("SwapTotal", 0) - memory.get("SwapFree", 0)),
        },
        "disk": {
            "path": "/",
            "total_bytes": disk_total,
            "used_bytes": disk_used,
            "free_bytes": disk_free,
            "percent": round((disk_used / disk_total) * 100, 2) if disk_total else 0.0,
        },
        "uptime_seconds": uptime,
    }


def api_token() -> str:
    token = os.environ.get("VENOM_API_TOKEN", "").strip()
    if token:
        return token
    try:
        return API_TOKEN_FILE.read_text(encoding="utf-8").strip()
    except OSError:
        return ""


def queue_entries() -> list[dict]:
    entries: list[dict] = []
    if not REQUESTS.is_dir():
        return entries
    for path in REQUESTS.glob("*.json"):
        data = read_json(path)
        if not isinstance(data, dict) or data.get("action") != "create":
            continue
        payload = data.get("payload") if isinstance(data.get("payload"), dict) else {}
        entries.append({
            "id": str(data.get("id") or ""),
            "name": str(payload.get("name") or "VPS"),
            "queued_at": int(data.get("queued_at") or 0),
        })
    entries.sort(key=lambda item: item["queued_at"])
    return entries


def queue_position(operation: str) -> dict:
    entries = queue_entries()
    total = len(entries)
    for index, entry in enumerate(entries):
        if entry["id"] == operation:
            return {"position": index + 1, "total": total}
    status = op_status(operation)
    if status.get("action") == "create" and status.get("state") in {"queued", "running"}:
        return {"position": 1, "total": max(1, total + 1)}
    return {"position": None, "total": total}


def status_payload(operation: str) -> dict:
    if not re.match(r"^[a-f0-9]{16,64}$", operation):
        raise ValueError("invalid operation id")
    data = op_status(operation)
    if not data:
        queue = queue_position(operation)
        return {
            "id": operation,
            "done": False,
            "ok": None,
            "state": "queued",
            "message": (
                f"Waiting in the provisioning queue (position {queue['position']} of {queue['total']})."
                if queue["position"] is not None else "Waiting for the VPS helper…"
            ),
            "queue_position": queue["position"],
            "queue_total": queue["total"],
            "result": {},
            "error": None,
        }
    state = str(data.get("state") or "running")
    queue = queue_position(operation) if state in {"queued", "running"} else {"position": None, "total": 0}
    return {
        "id": operation,
        "done": state in {"done", "failed"},
        "ok": data.get("ok"),
        "state": state,
        "message": str(data.get("message") or ""),
        "queue_position": queue["position"],
        "queue_total": queue["total"],
        "result": data.get("result") if isinstance(data.get("result"), dict) else {},
        "error": str(data["error"]) if data.get("error") else None,
    }


def api_queue(action: str, payload: dict, wait: float = 0.0) -> dict:
    operation = secrets.token_hex(16)
    request = {"id": operation, "action": action, "payload": payload, "queued_at": now()}
    prepared = REQUESTS / f"{operation}.json"
    temp = REQUESTS / f".{operation}.tmp"
    temp.write_text(json.dumps(request, separators=(",", ":")) + "\n", encoding="utf-8")
    os.chmod(temp, 0o660)
    os.replace(temp, prepared)

    if wait <= 0:
        return {"operation": operation}

    deadline = time.time() + wait
    while time.time() < deadline:
        status = status_payload(operation)
        if status["done"]:
            if status["ok"] is not True:
                raise RuntimeError(status["error"] or status["message"] or "the VPS helper rejected that request")
            return {"operation": operation, "result": status["result"]}
        time.sleep(0.25)
    raise RuntimeError("the VPS helper is taking too long to respond")


def api_cancel(operation: str) -> bool:
    if not re.match(r"^[a-f0-9]{16,64}$", operation):
        raise ValueError("invalid queue id")
    path = REQUESTS / f"{operation}.json"
    data = read_json(path)
    if not isinstance(data, dict) or data.get("action") != "create":
        return False
    try:
        path.unlink()
        return True
    except OSError:
        return False


NODE_CONSOLE_TOKENS = ROOT / "node-console-tokens"
NODE_CONSOLE_PORT = int(os.environ.get("VENOM_CONSOLE_PROXY_PORT", "6082"))


def create_console_ticket(instance_uuid: str) -> dict:
    """Create a single-use websockify ticket for one running guest."""
    state = public_state(instance_uuid)
    if state.get("state") != "running":
        raise ValueError("Start the VPS before opening its console.")
    mode = "vnc" if state.get("os") == "windows" else "serial"
    port = int(state.get("vnc_port") or 0) if mode == "vnc" else int(state.get("serial_port") or 0)
    if port <= 0:
        raise ValueError(
            "This VPS has no VNC display allocated yet." if mode == "vnc"
            else "Restart this VPS once to enable the interactive terminal console."
        )

    VNC_TOKENS.mkdir(parents=True, exist_ok=True)
    token = secrets.token_hex(24)
    target = VNC_TOKENS / f"{token}.cfg"
    target.write_text(f"{token}: 127.0.0.1:{port}\n", encoding="utf-8")
    os.chmod(target, 0o640)
    try:
        shutil.chown(target, group="www-data")
    except (LookupError, PermissionError, OSError):
        pass

    return {"token": token, "mode": mode, "portal": port}


class NodeConsoleProxy(socketserver.BaseRequestHandler):
    """Raw TCP relay that lets the panel nginx reach a remote node's websockify.

    The browser opens /node-console-ws?token=<local-ticket> on the panel. The
    panel wrote a JSON ticket containing the remote node API address and a
    remote websockify token. This handler replays the WebSocket handshake with
    the remote token and then blindly pipes bytes in both directions, so the
    remote websockify performs the actual WebSocket handshake and framing.
    """

    def handle(self) -> None:
        client = self.request
        client.settimeout(15)
        try:
            raw = b""
            while b"\r\n\r\n" not in raw and len(raw) < 32768:
                chunk = client.recv(4096)
                if not chunk:
                    return
                raw += chunk
        except OSError:
            return

        head, _, rest = raw.partition(b"\r\n\r\n")
        try:
            lines = head.decode("iso-8859-1").split("\r\n")
            method, target, version = lines[0].split(" ", 2)
            query = parse_qs(urlparse(target).query)
            token = (query.get("token") or [""])[-1]
            ticket = read_json(NODE_CONSOLE_TOKENS / f"{token}.json") if token else None
            if not isinstance(ticket, dict):
                client.sendall(b"HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n")
                return
            host = str(ticket.get("host") or "")
            port = int(ticket.get("port") or 0)
            remote_token = str(ticket.get("remote_token") or "")
            age = time.time() - float(ticket.get("created_at") or 0)
            if not host or port <= 0 or not remote_token or age > 300:
                try:
                    (NODE_CONSOLE_TOKENS / f"{token}.json").unlink()
                except OSError:
                    pass
                client.sendall(b"HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n")
                return

            upstream = socket.create_connection((host, port), timeout=15)
            request = [f"{method} /console-ws?token={remote_token} {version}"]
            for line in lines[1:]:
                if line:
                    request.append(line)
            upstream.sendall(("\r\n".join(request) + "\r\n\r\n").encode("iso-8859-1") + rest)
        except (OSError, ValueError):
            try:
                client.sendall(b"HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\n\r\n")
            except OSError:
                pass
            return

        client.settimeout(None)
        upstream.settimeout(None)

        # Blind bidirectional pipe.
        try:
            while True:
                readable, _, _ = select.select([client, upstream], [], [])
                if not readable:
                    break
                for source in readable:
                    try:
                        data = source.recv(65536)
                    except OSError:
                        data = b""
                    if not data:
                        return
                    destination = upstream if source is client else client
                    destination.sendall(data)
        except OSError:
            pass
        finally:
            try:
                upstream.close()
            except OSError:
                pass


def start_console_proxy() -> None:
    try:
        NODE_CONSOLE_TOKENS.mkdir(parents=True, exist_ok=True)
        os.chmod(NODE_CONSOLE_TOKENS, 0o770)
        shutil.chown(NODE_CONSOLE_TOKENS, group="www-data")
    except (OSError, LookupError, PermissionError):
        pass
    try:
        server = socketserver.ThreadingTCPServer(("127.0.0.1", NODE_CONSOLE_PORT), NodeConsoleProxy)
        server.daemon_threads = True
    except OSError as exc:
        log(f"console proxy could not bind 127.0.0.1:{NODE_CONSOLE_PORT}: {exc}")
        return
    thread = threading.Thread(target=server.serve_forever, name="venom-console-proxy", daemon=True)
    thread.start()
    log(f"console proxy listening on 127.0.0.1:{NODE_CONSOLE_PORT}")


class NodeApiHandler(BaseHTTPRequestHandler):
    server_version = "VenomNodeApi/" + VERSION
    protocol_version = "HTTP/1.1"

    def log_message(self, fmt: str, *args) -> None:  # keep the journal tidy
        log("api " + (fmt % args))

    def _send(self, code: int, payload: dict) -> None:
        body = json.dumps(payload, separators=(",", ":")).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        try:
            self.wfile.write(body)
        except OSError:
            pass

    def _authorized(self) -> bool:
        expected = api_token()
        if not expected:
            self._send(503, {"ok": False, "error": "The node API token is not configured."})
            return False
        header = self.headers.get("Authorization", "")
        provided = header[7:].strip() if header.lower().startswith("bearer ") else ""
        if not secrets.compare_digest(provided, expected):
            self._send(401, {"ok": False, "error": "Unauthorized."})
            return False
        return True

    def _body(self) -> dict:
        try:
            length = int(self.headers.get("Content-Length") or 0)
        except ValueError:
            length = 0
        if length < 0 or length > 2_000_000:
            raise ValueError("request body is too large")
        raw = self.rfile.read(length) if length else b"{}"
        data = json.loads(raw or b"{}")
        if not isinstance(data, dict):
            raise ValueError("request body must be a JSON object")
        return data

    def _handle(self, method: str) -> None:
        parsed = urlparse(self.path)
        path = parsed.path.rstrip("/") or "/"
        query = {key: values[-1] for key, values in parse_qs(parsed.query).items()}
        if not self._authorized():
            return
        try:
            if method == "GET" and path in {"/health", "/api/health", "/api/vps/health"}:
                caps = capabilities()
                self._send(200, {"ok": True, "version": VERSION, "hostname": socket.gethostname(),
                                 "metrics": node_metrics(), "capabilities": caps})
                return
            if method == "GET" and path in {"/metrics", "/api/metrics", "/api/vps/metrics"}:
                self._send(200, {"ok": True, "metrics": node_metrics()})
                return
            if method == "GET" and path in {"/capabilities", "/api/vps/capabilities"}:
                self._send(200, {"ok": True, "capabilities": capabilities()})
                return
            if method == "GET" and path in {"/instances", "/api/vps/instances"}:
                self._send(200, {"ok": True, "instances": list_instances()})
                return
            if method == "GET" and path in {"/status", "/api/vps/status"}:
                self._send(200, {"ok": True, "status": status_payload(str(query.get("operation") or ""))})
                return
            if method == "GET" and path in {"/queue", "/api/vps/queue"}:
                self._send(200, {"ok": True, "queue": queue_entries()})
                return
            if method == "GET" and path in {"/queue-position", "/api/vps/queue-position"}:
                self._send(200, {"ok": True, "queue": queue_position(str(query.get("operation") or ""))})
                return
            if method == "GET" and path in {"/logs", "/api/vps/logs"}:
                try:
                    lines = max(1, min(int(query.get("lines") or 200), 2000))
                except ValueError:
                    lines = 200
                self._send(200, {"ok": True, "logs": tail_text(LOG, lines * 200)})
                return

            if method != "POST":
                self._send(405, {"ok": False, "error": "Method not allowed."})
                return
            body = self._body()
            data = body.get("payload") if isinstance(body.get("payload"), dict) else body

            if path in {"/create", "/api/vps/create"}:
                uuid = str(data.get("uuid") or "").strip().lower()
                if not UUID_RE.match(uuid):
                    raise ValueError("invalid instance uuid")
                result = api_queue("create", data, wait=0)
                self._send(202, {"ok": True, "operation": result["operation"], "uuid": uuid})
                return
            if path in {"/action", "/api/vps/action"}:
                uuid = str(data.get("uuid") or "").strip().lower()
                action = str(data.get("action") or "").strip()
                if not UUID_RE.match(uuid):
                    raise ValueError("invalid instance uuid")
                options = data.get("options") if isinstance(data.get("options"), dict) else {}
                payload = {"uuid": uuid, **options}
                result = api_queue(action, payload, wait=0)
                self._send(202, {"ok": True, "operation": result["operation"]})
                return
            if path in {"/cancel", "/api/vps/cancel"}:
                self._send(200, {"ok": True, "cancelled": api_cancel(str(data.get("operation") or ""))})
                return
            if path in {"/guest/exec", "/api/vps/guest/exec"}:
                uuid = str(data.get("uuid") or "").strip().lower()
                if not UUID_RE.match(uuid):
                    raise ValueError("invalid instance uuid")
                command = str(data.get("command") or "")
                if not command.strip():
                    raise ValueError("command is required")
                if len(command) > 8000:
                    raise ValueError("command is too long")
                self._send(200, {"ok": True, "result": guest_exec(uuid, command)})
                return
            if path in {"/guest/read", "/api/vps/guest/read"}:
                uuid = str(data.get("uuid") or "").strip().lower()
                target = str(data.get("path") or "")
                if not UUID_RE.match(uuid) or not target.startswith("/"):
                    raise ValueError("invalid guest file request")
                self._send(200, {"ok": True, "result": {"content": guest_read(uuid, target)}})
                return
            if path in {"/guest/write", "/api/vps/guest/write"}:
                uuid = str(data.get("uuid") or "").strip().lower()
                target = str(data.get("path") or "")
                if not UUID_RE.match(uuid) or not target.startswith("/"):
                    raise ValueError("invalid guest file request")
                guest_write(uuid, target, str(data.get("content") or ""))
                self._send(200, {"ok": True, "result": {"path": target}})
                return
            if path in {"/console-ticket", "/api/vps/console-ticket"}:
                uuid = str(data.get("uuid") or "").strip().lower()
                if not UUID_RE.match(uuid):
                    raise ValueError("invalid instance uuid")
                self._send(200, {"ok": True, "ticket": create_console_ticket(uuid)})
                return
            if path in {"/pull-image", "/api/vps/pull-image"}:
                result = api_queue("pull_image", {
                    "image": str(data.get("image") or ""),
                    "image_url": str(data.get("image_url") or ""),
                }, wait=0)
                self._send(202, {"ok": True, "operation": result["operation"]})
                return

            sync = {
                "/credentials": ("credentials", {}),
                "/backups": ("backup_list", {}),
                "/backups/delete": ("backup_delete", {"backup": str(data.get("backup") or "")}),
                "/autostart": ("set_autostart", {"enabled": bool(data.get("enabled"))}),
                "/update": ("update_config", {key: data[key] for key in ("name", "hostname", "memory_mb", "vcpu") if key in data}),
                "/tunnel": ("tunnel_" + str(data.get("action") or "status"), {
                    key: data[key] for key in ("provider", "mode", "guest_port") if key in data
                }),
                "/backups/create": ("backup_create", {"label": str(data.get("label") or "")}),
                "/backups/restore": ("backup_restore", {"backup": str(data.get("backup") or "")}),
            }
            if path in {"/credentials", "/api/vps/credentials", "/backups", "/api/vps/backups",
                        "/backups/delete", "/api/vps/backups/delete", "/autostart", "/api/vps/autostart",
                        "/update", "/api/vps/update", "/tunnel", "/api/vps/tunnel",
                        "/backups/create", "/api/vps/backups/create",
                        "/backups/restore", "/api/vps/backups/restore"}:
                normalized = path[len("/api/vps"):] if path.startswith("/api/vps") else path
                action, extra = sync[normalized]
                uuid = str(data.get("uuid") or "").strip().lower()
                if not UUID_RE.match(uuid):
                    raise ValueError("invalid instance uuid")
                wait = 75.0 if action.startswith("tunnel_") else 20.0
                result = api_queue(action, {"uuid": uuid, **extra}, wait=wait)
                self._send(200, {"ok": True, "result": result.get("result", {}),
                                 "operation": result.get("operation")})
                return

            self._send(404, {"ok": False, "error": "Unknown endpoint."})
        except ValueError as exc:
            self._send(422, {"ok": False, "error": str(exc)})
        except RuntimeError as exc:
            self._send(409, {"ok": False, "error": str(exc)})
        except Exception as exc:  # noqa: BLE001
            log(f"api error: {exc}")
            self._send(500, {"ok": False, "error": "The node API could not complete that request."})

    def do_GET(self) -> None:  # noqa: N802
        path = urlparse(self.path).path.rstrip("/") or "/"
        if path in {"/console-ws", "/api/vps/console-ws"}:
            self._proxy_console()
            return
        self._handle("GET")

    def do_POST(self) -> None:  # noqa: N802
        self._handle("POST")

    def _proxy_console(self) -> None:
        """Relay a browser console WebSocket to the node-local websockify.

        Remote panels cannot reach the node's 127.0.0.1:6081, so they connect
        here with a short-lived websockify token. We validate the token against
        the token directory, replay the upgrade to the local bridge and then
        pipe raw bytes both ways.
        """
        query = {key: values[-1] for key, values in parse_qs(urlparse(self.path).query).items()}
        token = str(query.get("token") or "").strip()
        if not token or not (VNC_TOKENS / f"{token}.cfg").is_file():
            self._send(403, {"ok": False, "error": "Invalid console token."})
            return
        try:
            upstream = socket.create_connection(("127.0.0.1", 6081), timeout=15)
        except OSError:
            self._send(502, {"ok": False, "error": "The console bridge is not running."})
            return

        lines = [f"GET /console-ws?token={token} HTTP/1.1"]
        for key, value in self.headers.items():
            if key.lower() in {"host", "content-length", "connection", "upgrade"}:
                continue
            lines.append(f"{key}: {value}")
        lines.append("Host: 127.0.0.1:6081")
        lines.append("Connection: Upgrade")
        lines.append("Upgrade: websocket")
        try:
            upstream.sendall(("\r\n".join(lines) + "\r\n\r\n").encode("iso-8859-1"))
            upstream.settimeout(15)
            data = b""
            while b"\r\n\r\n" not in data and len(data) < 65536:
                chunk = upstream.recv(4096)
                if not chunk:
                    break
                data += chunk
        except OSError:
            try:
                upstream.close()
            except OSError:
                pass
            self._send(502, {"ok": False, "error": "The console bridge did not answer."})
            return

        head, _, rest = data.partition(b"\r\n\r\n")
        if b" 101 " not in head.split(b"\r\n")[0]:
            try:
                self.connection.sendall(data)
            except OSError:
                pass
            try:
                upstream.close()
            except OSError:
                pass
            self.close_connection = True
            return

        client = self.connection
        try:
            client.sendall(head + b"\r\n\r\n" + rest)
            client.settimeout(None)
            upstream.settimeout(None)
            while True:
                readable, _, _ = select.select([client, upstream], [], [])
                for source in readable:
                    try:
                        chunk = source.recv(65536)
                    except OSError:
                        chunk = b""
                    if not chunk:
                        return
                    destination = upstream if source is client else client
                    destination.sendall(chunk)
        except OSError:
            pass
        finally:
            try:
                upstream.close()
            except OSError:
                pass


def start_node_api() -> None:
    if not api_token():
        log("node API disabled (no token at " + str(API_TOKEN_FILE) + ")")
        return
    try:
        server = ThreadingHTTPServer((API_HOST, API_PORT), NodeApiHandler)
    except OSError as exc:
        log(f"node API could not bind {API_HOST}:{API_PORT}: {exc}")
        return
    thread = threading.Thread(target=server.serve_forever, name="venom-node-api", daemon=True)
    thread.start()
    log(f"node API listening on {API_HOST}:{API_PORT}")


def prepare_directories() -> None:
    for path, mode, group in (
        (ROOT, 0o755, "root"),
        (REQUESTS, 0o770, "www-data"),
        (STATUS, 0o750, "www-data"),
        (INSTANCES, 0o700, "root"),
        (IMAGES, 0o700, "root"),
        (VNC_TOKENS, 0o770, "www-data"),
        (NODE_CONSOLE_TOKENS, 0o770, "www-data"),
    ):
        path.mkdir(parents=True, exist_ok=True)
        os.chmod(path, mode)
        try:
            shutil.chown(path, "root", group)
        except (LookupError, PermissionError):
            pass

    # The node API uses a bearer token. agent.py writes the panel node token
    # here on remote nodes; standalone installs get a random one.
    API_TOKEN_FILE.parent.mkdir(parents=True, exist_ok=True)
    os.chmod(API_TOKEN_FILE.parent, 0o700)
    if not API_TOKEN_FILE.is_file():
        API_TOKEN_FILE.write_text(secrets.token_hex(32) + "\n", encoding="utf-8")
        os.chmod(API_TOKEN_FILE, 0o600)


def reconcile_statuses() -> None:
    """Mark operations interrupted by a restart as failed instead of leaving them stuck."""
    if not STATUS.is_dir():
        return
    for path in STATUS.glob("*.json"):
        data = read_json(path, {}) or {}
        if data.get("state") in {"queued", "running"}:
            data.update({
                "state": "failed",
                "ok": False,
                "error": "The VPS helper restarted before this operation finished. Please retry.",
                "message": "Interrupted by a helper restart",
                "updated_at": now(),
            })
            write_json(path, data)
            log(f"marked interrupted operation {path.stem} as failed")


def main() -> None:
    prepare_directories()
    reconcile_statuses()
    write_snapshot()
    autostart_instances()
    start_node_api()
    start_console_proxy()
    watcher()


if __name__ == "__main__":
    main()
