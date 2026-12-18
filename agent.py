#!/usr/bin/env python3
"""Venom Node Agent.

One-file installer and maintainer for a Venom / Pterodactyl node.

Run it on any fresh Linux VPS (Ubuntu, Debian, Rocky, AlmaLinux, ...) and it
installs everything the panel needs:

  * Docker + Wings, registered with your panel and served on port 8080.
  * The Venom VPS helper: real QEMU/KVM virtual machines, cloud images, a
    serial/VNC browser console, public tunnels, backups and metrics.
  * The authenticated node API on port 8787 that lets a panel on another
    machine create and manage VPS instances on this node.

Three ways to configure the node:

  1. Automatic  - panel URL + Application API key. The agent can even create
                  the node and its allocations for you.
  2. Manual     - paste the node UUID, token id and token from Admin -> Nodes.
  3. Paste      - paste a complete config.yml produced by the panel.

Examples
--------
  sudo python3 agent.py
  sudo python3 agent.py install --panel-url https://panel.example.com \\
      --api-key ptla_xxx --create-node --node-name "Frankfurt 1" \\
      --fqdn 203.0.113.10 --yes
  sudo python3 agent.py vps list
  sudo python3 agent.py vps-helper
  sudo python3 agent.py status
  sudo python3 agent.py update

The file uses only the Python standard library. It never prints tokens and
stores node secrets only in /etc/pterodactyl/config.yml and
/etc/venom/vps-api.token (both mode 0600).
"""

from __future__ import annotations

import argparse
import getpass
import ipaddress
import json
import os
import platform
import re
import secrets
import shutil
import socket
import ssl
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

AGENT_VERSION = "1.3.0"

CONFIG_DIR = Path("/etc/pterodactyl")
CONFIG_FILE = CONFIG_DIR / "config.yml"
WINGS_BIN = Path("/usr/local/bin/wings")
WINGS_UNIT = Path("/etc/systemd/system/wings.service")
DATA_DIR = Path("/var/lib/pterodactyl/volumes")
STATE_FILE = Path("/etc/venom-agent.json")
LOG_FILE = Path("/var/log/venom-agent.log")

DEFAULT_DAEMON_PORT = 8080
# Wings moves to loopback here; nginx owns :8080 and routes VPS API traffic
# to the helper on :8787. The panel only ever needs the one public port.
INTERNAL_DAEMON_PORT = 8081
DEFAULT_SFTP_PORT = 2022
DEFAULT_ALLOCATIONS = "25565-25600"
WINGS_RELEASES = "https://github.com/pterodactyl/wings/releases"
HELPER_DIR = Path("/usr/local/lib/venom")
HELPER_BIN = HELPER_DIR / "venom-vpsd.py"
HELPER_UNIT = Path("/etc/systemd/system/venom-vpsd.service")
HELPER_VNC_UNIT = Path("/etc/systemd/system/venom-vnc.service")
HELPER_FILES = ("venom-vpsd.py", "venom-vpsd.service", "venom-vnc.service")
HELPER_DOWNLOAD_PATH = "/downloads/venom/"
NGINX_SITE = Path("/etc/nginx/sites-available/venom-node")
NGINX_ENABLED = Path("/etc/nginx/sites-enabled/venom-node")
NGINX_UPGRADE_CONF = Path("/etc/nginx/conf.d/venom-node-upgrade.conf")

UNIT_TEMPLATE = """[Unit]
Description=Venom Wings Daemon
After=docker.service
Requires=docker.service
PartOf=docker.service

[Service]
User=root
WorkingDirectory=/etc/pterodactyl
LimitNOFILE=4096
PIDFile=/var/run/wings/daemon.pid
ExecStart=/usr/local/bin/wings
Restart=on-failure
StartLimitInterval=180
StartLimitBurst=30
RestartSec=5s

[Install]
WantedBy=multi-user.target
"""

# ---------------------------------------------------------------------------
# Terminal helpers
# ---------------------------------------------------------------------------
_COLOR = sys.stdout.isatty() and os.environ.get("NO_COLOR") is None


def _c(text: str, code: str) -> str:
    return f"\033[{code}m{text}\033[0m" if _COLOR else text


def say(message: str = "") -> None:
    print(message, flush=True)


def step(message: str) -> None:
    say("")
    say(_c(f"==> {message}", "1;36"))


def ok(message: str) -> None:
    say(_c(f"  [ok] {message}", "32"))


def warn(message: str) -> None:
    say(_c(f"  [warn] {message}", "33"))


def fail(message: str) -> None:
    say(_c(f"  [error] {message}", "31"))


def detail(message: str) -> None:
    say(f"       {message}")


def log(message: str, level: str = "INFO") -> None:
    try:
        LOG_FILE.parent.mkdir(parents=True, exist_ok=True)
        stamp = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())
        with LOG_FILE.open("a", encoding="utf-8") as handle:
            handle.write(f"[{stamp}] {level} {message}\n")
        os.chmod(LOG_FILE, 0o600)
    except OSError:
        pass


def mask(value: str, keep: int = 4) -> str:
    value = str(value or "")
    if len(value) <= keep * 2:
        return "***"
    return f"{value[:keep]}...{value[-keep:]}"


def die(message: str, code: int = 1) -> None:
    fail(message)
    log(message, "ERROR")
    raise SystemExit(code)


LOGO = r"""
 ██╗   ██╗███████╗███╗   ██╗ ██████╗ ███╗   ███╗
 ██║   ██║██╔════╝████╗  ██║██╔═══██╗████╗ ████║
 ██║   ██║█████╗  ██╔██╗ ██║██║   ██║██╔████╔██║
 ╚██╗ ██╔╝██╔══╝  ██║╚██╗██║██║   ██║██║╚██╔╝██║
  ╚████╔╝ ███████╗██║ ╚████║╚██████╔╝██║ ╚═╝ ██║
   ╚═══╝  ╚══════╝╚═╝  ╚═══╝ ╚═════╝ ╚═╝     ╚═╝
"""


def service_active(name: str) -> bool:
    if not systemd_available():
        return False
    probe = run(["systemctl", "is-active", name], check=False, timeout=10)
    return (probe.stdout or "").strip() == "active"


def print_banner() -> None:
    width = shutil.get_terminal_size((80, 24)).columns
    say()
    if width >= 64:
        for line in LOGO.strip("\n").splitlines():
            say(_c(line, "1;35"))
    else:
        say(_c("  V E N O M   ·   N O D E", "1;35"))
    say(_c(f"  Node agent v{AGENT_VERSION}  ·  game servers + real VPS", "2"))
    say(_c("  " + "─" * min(width - 2, 58), "2"))


def print_panel_state() -> None:
    state = load_state()
    panel = str(state.get("panel_url") or "")
    if panel:
        suffix = f"  ·  node {state.get('node_id')}" if state.get("node_id") else ""
        panel_line = f"{panel}{suffix}"
    else:
        panel_line = "not configured yet"
    say(f"  Panel    {_c(panel_line, '36')}")
    say(f"  Host     {distro_name()} / {platform.machine()}  ·  {detect_memory_mib()} MiB RAM")
    say(f"  Wings    {_c('active', '32') if service_active('wings') else _c('not active', '33')}"
        f"    Helper   {_c('active', '32') if service_active('venom-vpsd') else _c('not active', '33')}")
    say()


# ---------------------------------------------------------------------------
# Interactive input
# ---------------------------------------------------------------------------
def ask(label: str, default: Optional[str] = None, required: bool = False,
        secret: bool = False, allow_empty: bool = False) -> str:
    suffix = f" {_c('[' + default + ']', '2')}" if default else ""
    prompt = f"  {label}{suffix}: "
    while True:
        try:
            if secret:
                value = getpass.getpass(prompt)
            else:
                value = input(prompt)
        except (EOFError, KeyboardInterrupt):
            say("")
            raise SystemExit(130)
        value = value.strip()
        if value:
            return value
        if default is not None:
            return default
        if allow_empty:
            return ""
        if not required:
            return ""
        fail("This value is required.")


def ask_secret(label: str, default: Optional[str] = None) -> str:
    return ask(label, default=default, required=True, secret=True)


def ask_yes_no(label: str, default: bool = True) -> bool:
    hint = "Y/n" if default else "y/N"
    while True:
        try:
            value = input(f"  {label} [{hint}]: ").strip().lower()
        except (EOFError, KeyboardInterrupt):
            say("")
            raise SystemExit(130)
        if not value:
            return default
        if value in {"y", "yes"}:
            return True
        if value in {"n", "no"}:
            return False


def ask_choice(label: str, choices: List[str], default: int = 1, show: bool = True) -> int:
    if show:
        for index, choice in enumerate(choices, start=1):
            say(f"    {index}) {choice}")
    while True:
        raw = ask(label, default=str(default))
        try:
            number = int(raw)
        except ValueError:
            fail("Enter a number.")
            continue
        if 1 <= number <= len(choices):
            return number
        fail(f"Choose 1-{len(choices)}.")


# ---------------------------------------------------------------------------
# Shell helpers
# ---------------------------------------------------------------------------
def run(cmd: List[str], check: bool = True, timeout: Optional[int] = 600,
        capture: bool = True, env: Optional[Dict[str, str]] = None) -> subprocess.CompletedProcess:
    printable = " ".join(cmd)
    log(f"run: {printable}")
    try:
        result = subprocess.run(
            cmd,
            check=False,
            timeout=timeout,
            text=True,
            capture_output=capture,
            env={**os.environ, **(env or {})},
        )
    except FileNotFoundError:
        if check:
            raise RuntimeError(f"Command not found: {cmd[0]}")
        return subprocess.CompletedProcess(cmd, 127, "", f"{cmd[0]} not found")
    except subprocess.TimeoutExpired:
        if check:
            raise RuntimeError(f"Command timed out: {printable}")
        return subprocess.CompletedProcess(cmd, 124, "", "timed out")

    output = ((result.stdout or "") + (result.stderr or "")).strip()
    if result.returncode != 0:
        log(f"command failed ({result.returncode}): {printable}\n{output[-2000:]}", "WARN")
        if check:
            raise RuntimeError(
                f"Command failed ({result.returncode}): {printable}\n{output[-1500:]}"
            )
    return result


def have(binary: str) -> bool:
    return shutil.which(binary) is not None


def systemd_available() -> bool:
    return Path("/run/systemd/system").is_dir() and have("systemctl")


def write_file(path: Path, content: str, mode: int) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(path.name + ".tmp")
    tmp.write_text(content, encoding="utf-8")
    os.chmod(tmp, mode)
    os.replace(tmp, path)


def backup(path: Path) -> Optional[Path]:
    if not path.is_file():
        return None
    suffix = time.strftime("%Y%m%d-%H%M%S")
    target = path.with_name(f"{path.name}.bak-{suffix}")
    shutil.copy2(path, target)
    return target


def port_free(port: int) -> bool:
    sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    try:
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        sock.bind(("0.0.0.0", port))
        return True
    except OSError:
        return False
    finally:
        sock.close()


# ---------------------------------------------------------------------------
# YAML output (small, dependency-free emitter for the Wings config)
# ---------------------------------------------------------------------------
def _yaml_scalar(value: Any) -> str:
    if value is True:
        return "true"
    if value is False:
        return "false"
    if value is None:
        return "null"
    if isinstance(value, (int, float)):
        return str(value)
    # JSON strings are valid YAML double-quoted scalars.
    return json.dumps(str(value), ensure_ascii=False)


def _yaml_key(key: Any) -> str:
    key = str(key)
    return key if re.match(r"^[A-Za-z0-9_.-]+$", key) else json.dumps(key)


def yaml_dump(data: Dict[str, Any], indent: int = 0) -> str:
    pad = " " * indent
    lines: List[str] = []
    for key, value in data.items():
        if isinstance(value, dict):
            if value:
                lines.append(f"{pad}{_yaml_key(key)}:")
                lines.append(yaml_dump(value, indent + 2))
            else:
                lines.append(f"{pad}{_yaml_key(key)}: {{}}")
        elif isinstance(value, (list, tuple)):
            if not value:
                lines.append(f"{pad}{_yaml_key(key)}: []")
            else:
                lines.append(f"{pad}{_yaml_key(key)}:")
                for item in value:
                    if isinstance(item, (dict, list)):
                        lines.append(f"{pad}  - {json.dumps(item, ensure_ascii=False)}")
                    else:
                        lines.append(f"{pad}  - {_yaml_scalar(item)}")
        else:
            lines.append(f"{pad}{_yaml_key(key)}: {_yaml_scalar(value)}")
    return "\n".join(lines)


# ---------------------------------------------------------------------------
# HTTP / Panel API
# ---------------------------------------------------------------------------
def ssl_context(insecure: bool) -> ssl.SSLContext:
    if insecure:
        context = ssl.create_default_context()
        context.check_hostname = False
        context.verify_mode = ssl.CERT_NONE
        return context
    return ssl.create_default_context()


def http_request(method: str, url: str, token: Optional[str] = None,
                 payload: Any = None, timeout: int = 60,
                 insecure: bool = False) -> Tuple[int, Any, str]:
    data = None
    headers = {"Accept": "application/json", "User-Agent": f"venom-agent/{AGENT_VERSION}"}
    if payload is not None:
        data = json.dumps(payload).encode("utf-8")
        headers["Content-Type"] = "application/json"
    if token:
        headers["Authorization"] = f"Bearer {token}"

    request = urllib.request.Request(url, data=data, headers=headers, method=method.upper())
    opener = urllib.request.build_opener(
        urllib.request.HTTPSHandler(context=ssl_context(insecure))
    )
    try:
        with opener.open(request, timeout=timeout) as response:
            body = response.read().decode("utf-8", "replace")
            code = response.status
    except urllib.error.HTTPError as exc:
        body = exc.read().decode("utf-8", "replace")
        code = exc.code
    except urllib.error.URLError as exc:
        raise RuntimeError(f"Could not reach {url}: {exc.reason}")

    parsed: Any = None
    if body.strip():
        try:
            parsed = json.loads(body)
        except json.JSONDecodeError:
            parsed = body
    return code, parsed, body


def api_call(base: str, method: str, path: str, token: str, payload: Any = None,
             insecure: bool = False, allow: Tuple[int, ...] = (200, 201, 204)) -> Any:
    url = base.rstrip("/") + path
    code, parsed, body = http_request(method, url, token=token, payload=payload, insecure=insecure)
    if code not in allow:
        message = body.strip()[:800] or f"HTTP {code}"
        raise RuntimeError(f"Panel API {method} {path} returned HTTP {code}: {message}")
    return parsed


def api_send_raw(method: str, url: str, token: str, body: bytes, content_type: str,
                 insecure: bool = False, timeout: int = 300) -> Tuple[int, bytes]:
    headers = {
        "Accept": "application/json",
        "User-Agent": f"venom-agent/{AGENT_VERSION}",
        "Content-Type": content_type,
        "Authorization": f"Bearer {token}",
    }
    request = urllib.request.Request(url, data=body, headers=headers, method=method.upper())
    opener = urllib.request.build_opener(urllib.request.HTTPSHandler(context=ssl_context(insecure)))
    try:
        with opener.open(request, timeout=timeout) as response:
            return response.status, response.read()
    except urllib.error.HTTPError as exc:
        return exc.code, exc.read()
    except urllib.error.URLError as exc:
        raise RuntimeError(f"Could not reach {url}: {exc.reason}")


def api_download(url: str, token: str, insecure: bool = False) -> bytes:
    request = urllib.request.Request(
        url,
        headers={
            "Accept": "*/*",
            "User-Agent": f"venom-agent/{AGENT_VERSION}",
            "Authorization": f"Bearer {token}",
        },
    )
    opener = urllib.request.build_opener(urllib.request.HTTPSHandler(context=ssl_context(insecure)))
    try:
        with opener.open(request, timeout=600) as response:
            return response.read()
    except urllib.error.HTTPError as exc:
        body = exc.read().decode("utf-8", "replace")
        raise RuntimeError(f"Panel API returned HTTP {exc.code}: {body[:800]}")
    except urllib.error.URLError as exc:
        raise RuntimeError(f"Could not reach {url}: {exc.reason}")


def normalize_panel_url(value: str) -> str:
    value = (value or "").strip()
    if not value:
        raise ValueError("The panel URL is required.")
    if not re.match(r"^https?://", value, re.I):
        host = value.split("/", 1)[0].lower()
        scheme = "http" if host.startswith(("127.", "localhost", "[::1]")) else "https"
        value = f"{scheme}://{value}"
    parsed = urllib.parse.urlparse(value)
    if parsed.scheme not in ("http", "https") or not parsed.netloc:
        raise ValueError("That does not look like a valid http(s) panel URL.")
    return value.rstrip("/")


def detect_public_ip() -> str:
    for url in ("https://api.ipify.org", "https://ifconfig.me/ip", "https://icanhazip.com"):
        try:
            code, _, body = http_request("GET", url, timeout=8)
            candidate = body.strip().splitlines()[0].strip()
            if code == 200 and re.match(r"^[0-9a-fA-F:.]+$", candidate):
                return candidate
        except Exception:  # noqa: BLE001 - any failure just tries the next service
            continue
    try:
        candidate = socket.gethostbyname(socket.gethostname())
        if candidate and not candidate.startswith("127."):
            return candidate
    except OSError:
        pass
    return "127.0.0.1"


def detect_memory_mib() -> int:
    try:
        text = Path("/proc/meminfo").read_text(encoding="utf-8")
        match = re.search(r"^MemTotal:\s+(\d+)\s+kB", text, re.M)
        if match:
            return max(512, int(int(match.group(1)) / 1024))
    except OSError:
        pass
    return 4096


def detect_disk_mib(path: Path = Path("/var/lib")) -> int:
    try:
        usage = shutil.disk_usage(str(path if path.exists() else Path("/")))
        return max(2048, int(usage.free / 1024 / 1024))
    except OSError:
        return 20480


def distro_name() -> str:
    try:
        text = Path("/etc/os-release").read_text(encoding="utf-8")
        match = re.search(r"^PRETTY_NAME=\"?([^\"\n]+)", text, re.M)
        if match:
            return match.group(1)
    except OSError:
        pass
    return platform.platform()


def arch_asset() -> str:
    machine = platform.machine().lower()
    if machine in {"x86_64", "amd64"}:
        return "amd64"
    if machine in {"aarch64", "arm64"}:
        return "arm64"
    die(f"Unsupported CPU architecture: {machine}")


# ---------------------------------------------------------------------------
# Installation steps
# ---------------------------------------------------------------------------
def require_root(args: argparse.Namespace) -> None:
    if os.geteuid() == 0 or args.dry_run:
        return
    if have("sudo") and sys.stdin.isatty():
        say("Root is required; re-running with sudo...")
        os.execvp("sudo", ["sudo", sys.executable, os.path.abspath(__file__), *sys.argv[1:]])
    die("Run this agent as root: sudo python3 agent.py")


def install_packages() -> None:
    step("Installing base packages")
    if have("apt-get"):
        env = {"DEBIAN_FRONTEND": "noninteractive"}
        run(["apt-get", "update", "-qq"], env=env)
        run([
            "apt-get", "install", "-y", "-qq",
            "ca-certificates", "curl", "gnupg", "unzip", "tar", "xz-utils", "openssl", "nginx",
        ], env=env)
    elif have("dnf"):
        run(["dnf", "install", "-y", "ca-certificates", "curl", "gnupg2", "unzip", "tar", "xz", "openssl", "nginx"])
    elif have("yum"):
        run(["yum", "install", "-y", "ca-certificates", "curl", "gnupg2", "unzip", "tar", "xz", "openssl", "nginx"])
    elif have("apk"):
        run(["apk", "add", "ca-certificates", "curl", "gnupg", "unzip", "tar", "xz", "openssl", "nginx"])
    else:
        warn("No supported package manager found; assuming the base tools exist.")
    ok("Base tools ready")


def install_docker(args: argparse.Namespace) -> None:
    step("Docker")
    if args.skip_docker or args.allow_no_docker:
        if args.skip_docker:
            warn("Skipping Docker installation (--skip-docker).")
        return

    if have("docker"):
        info = run(["docker", "info"], check=False, timeout=30)
        if info.returncode == 0:
            ok("Docker is already installed and running")
            return
        if systemd_available():
            run(["systemctl", "enable", "--now", "docker"], check=False)
            info = run(["docker", "info"], check=False, timeout=30)
            if info.returncode == 0:
                ok("Docker started")
                return
        warn("Docker is installed but the daemon is not reachable; reinstalling it.")
    else:
        detail("Docker was not found; installing it from get.docker.com")

    script = Path(tempfile.gettempdir()) / "venom-get-docker.sh"
    try:
        code, _, body = http_request("GET", "https://get.docker.com", timeout=60)
        if code != 200 or "docker" not in body.lower():
            raise RuntimeError(f"Could not download the Docker installer (HTTP {code}).")
        write_file(script, body, 0o700)
        run(["sh", str(script)], timeout=900)
    finally:
        script.unlink(missing_ok=True)

    if systemd_available():
        run(["systemctl", "enable", "--now", "docker"], check=False)
    info = run(["docker", "info"], check=False, timeout=30)
    if info.returncode != 0:
        if args.allow_no_docker:
            warn("Docker is not usable yet; continuing because --allow-no-docker was passed.")
            return
        die(
            "Docker is not usable. Wings needs a working Docker daemon. "
            "If this is an unprivileged container, use a real VPS or pass --allow-no-docker."
        )
    ok("Docker is ready")


def prepare_user_and_dirs() -> None:
    step("Preparing the Wings directories")
    if not have("getent") or run(["getent", "passwd", "pterodactyl"], check=False).returncode != 0:
        if have("useradd"):
            run([
                "useradd", "--system", "--home", "/var/lib/pterodactyl",
                "--shell", "/usr/sbin/nologin", "pterodactyl",
            ], check=False)
    for directory in (Path("/var/lib/pterodactyl"), Path("/var/lib/pterodactyl/volumes"),
                      Path("/var/lib/pterodactyl/archives"), Path("/var/lib/pterodactyl/backups"),
                      Path("/var/log/pterodactyl"), Path("/run/wings")):
        directory.mkdir(parents=True, exist_ok=True)
        if directory != Path("/run/wings"):
            run(["chown", "-R", "pterodactyl:pterodactyl", str(directory)], check=False)
    CONFIG_DIR.mkdir(parents=True, exist_ok=True)
    os.chmod(CONFIG_DIR, 0o755)
    ok(f"Data directory: {DATA_DIR}")


def download_wings(version: Optional[str], insecure: bool, force: bool = False) -> None:
    step("Installing the Wings binary")
    if WINGS_BIN.is_file() and not force:
        probe = run([str(WINGS_BIN), "version"], check=False, timeout=20)
        if probe.returncode == 0:
            ok(f"Wings is already installed: {(probe.stdout or probe.stderr).strip().splitlines()[0]}")
            return

    asset = f"wings_linux_{arch_asset()}"
    if version:
        version = version.strip()
        if not version.startswith("v"):
            version = "v" + version
        url = f"{WINGS_RELEASES}/download/{version}/{asset}"
    else:
        url = f"{WINGS_RELEASES}/latest/download/{asset}"

    detail(f"Downloading {url}")
    tmp = WINGS_BIN.with_name("wings.download")
    try:
        request = urllib.request.Request(url, headers={"User-Agent": f"venom-agent/{AGENT_VERSION}"})
        opener = urllib.request.build_opener(urllib.request.HTTPSHandler(context=ssl_context(insecure)))
        with opener.open(request, timeout=180) as response, tmp.open("wb") as handle:
            total = 0
            while True:
                chunk = response.read(1024 * 256)
                if not chunk:
                    break
                handle.write(chunk)
                total += len(chunk)
        if total < 5 * 1024 * 1024:
            raise RuntimeError(f"The Wings download looks too small ({total} bytes).")
        with tmp.open("rb") as handle:
            if handle.read(4) != b"\x7fELF":
                raise RuntimeError("The downloaded file is not a Linux binary. Check the release URL/version.")
        os.chmod(tmp, 0o755)
        os.replace(tmp, WINGS_BIN)
    except urllib.error.HTTPError as exc:
        die(f"Could not download Wings (HTTP {exc.code}). Version {version or 'latest'} may not exist.")
    except Exception as exc:  # noqa: BLE001
        die(f"Wings download failed: {exc}")
    finally:
        tmp.unlink(missing_ok=True)

    probe = run([str(WINGS_BIN), "version"], check=False, timeout=20)
    if probe.returncode != 0:
        die("Wings was downloaded but does not run: " + ((probe.stderr or "").strip()[:500]))
    ok(f"Installed {(probe.stdout or probe.stderr).strip().splitlines()[0]}")


def extract_token_from_config(path: Path) -> Tuple[Optional[str], Optional[str], Optional[int]]:
    token = uuid = None
    port = None
    try:
        text = path.read_text(encoding="utf-8")
    except OSError:
        return None, None, None
    match = re.search(r"^token:\s*(.+)$", text, re.M)
    if match:
        token = match.group(1).strip().strip('"').strip("'")
    match = re.search(r"^uuid:\s*(.+)$", text, re.M)
    if match:
        uuid = match.group(1).strip().strip('"').strip("'")
    match = re.search(r"^\s+port:\s*(\d+)\s*$", text, re.M)
    if match:
        port = int(match.group(1))
    return token, uuid, port


def write_config_from_dict(config: Dict[str, Any], force: bool) -> None:
    if CONFIG_FILE.is_file() and not force:
        if not ask_yes_no(f"{CONFIG_FILE} already exists. Overwrite it?", default=True):
            die("Aborted to keep the existing configuration.")
    saved = backup(CONFIG_FILE)
    if saved:
        detail(f"Backup: {saved}")
    write_file(CONFIG_FILE, yaml_dump(config) + "\n", 0o600)
    ok(f"Wrote {CONFIG_FILE}")


def write_config_from_text(text: str, force: bool) -> None:
    if not re.search(r"^uuid:", text, re.M) or not re.search(r"^token:", text, re.M):
        die("That config does not contain both 'uuid:' and 'token:'.")
    if CONFIG_FILE.is_file() and not force:
        if not ask_yes_no(f"{CONFIG_FILE} already exists. Overwrite it?", default=True):
            die("Aborted to keep the existing configuration.")
    saved = backup(CONFIG_FILE)
    if saved:
        detail(f"Backup: {saved}")
    write_file(CONFIG_FILE, text if text.endswith("\n") else text + "\n", 0o600)
    ok(f"Wrote {CONFIG_FILE}")


def configure_unified_port(public_port: int) -> None:
    """Expose Wings and the VPS API on one public port.

    Wings listens on 127.0.0.1:8081. nginx owns the daemon port (default
    8080): /api/vps/* and /health go to the VPS helper on 127.0.0.1:8787,
    every other request (including WebSocket upgrades) goes to Wings.
    """
    step("Configuring one node port for game servers and VPS")
    if not CONFIG_FILE.is_file():
        die("Wings configuration is missing; cannot configure the node proxy.")

    text = CONFIG_FILE.read_text(encoding="utf-8")
    match = re.search(r"(?ms)^api:\s*\n(?P<body>.*?)(?=^\S|\Z)", text)
    if not match:
        die("Wings configuration has no 'api:' section.")
    body = match.group("body")

    def replace_or_add(block: str, key: str, value: str) -> str:
        pattern = rf"(?m)^(\s+){re.escape(key)}:.*$"
        if re.search(pattern, block):
            return re.sub(pattern, rf"\1{key}: {value}", block, count=1)
        return f"  {key}: {value}\n" + block

    body = replace_or_add(body, "host", "127.0.0.1")
    body = replace_or_add(body, "port", str(INTERNAL_DAEMON_PORT))
    # nginx terminates plain HTTP on the public port; TLS is left to a
    # reverse proxy in front of the node when one is configured.
    body = re.sub(r"(?m)^(\s+)(enabled):\s*true\s*$", r"\1\2: false", body, count=1)
    text = text[:match.start("body")] + body + text[match.end("body"):]
    saved = backup(CONFIG_FILE)
    if saved:
        detail(f"Backup: {saved}")
    write_file(CONFIG_FILE, text, 0o600)

    write_file(
        NGINX_UPGRADE_CONF,
        "map $http_upgrade $venom_connection {\n"
        "    default upgrade;\n"
        "    ''      close;\n"
        "}\n",
        0o644,
    )

    site = f"""server {{
    listen {public_port};
    server_name _;
    client_max_body_size 1024m;

    # VPS guest consoles (xterm.js serial and Windows VNC). The helper
    # validates short-lived tickets and bridges them to node-loopback
    # websockify; Wings must never see these paths.
    location /console-ws {{
        proxy_pass http://127.0.0.1:8787;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $venom_connection;
        proxy_read_timeout 3600;
        proxy_send_timeout 3600;
        proxy_buffering off;
    }}

    location /vnc-ws {{
        proxy_pass http://127.0.0.1:8787;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $venom_connection;
        proxy_read_timeout 3600;
        proxy_send_timeout 3600;
        proxy_buffering off;
    }}

    # Real VPS API - same public port as Wings.
    location /api/vps {{
        proxy_pass http://127.0.0.1:8787;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $venom_connection;
        proxy_read_timeout 3600;
        proxy_send_timeout 3600;
    }}

    location = /health {{
        proxy_pass http://127.0.0.1:8787/health;
        proxy_set_header Host $host;
    }}

    # Game servers, Wings API and console WebSockets.
    location / {{
        proxy_pass http://127.0.0.1:{INTERNAL_DAEMON_PORT};
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $venom_connection;
        proxy_read_timeout 3600;
        proxy_send_timeout 3600;
    }}
}}
"""
    write_file(NGINX_SITE, site, 0o644)
    NGINX_ENABLED.parent.mkdir(parents=True, exist_ok=True)
    if NGINX_ENABLED.is_symlink() or NGINX_ENABLED.exists():
        NGINX_ENABLED.unlink()
    NGINX_ENABLED.symlink_to(NGINX_SITE)
    run(["nginx", "-t"])
    run(["systemctl", "enable", "--now", "nginx"], check=False)
    run(["systemctl", "reload", "nginx"], check=False)
    ok(f"Port {public_port} now serves Wings and the VPS API")


def install_unit() -> None:
    step("Installing the systemd service")
    if not systemd_available():
        die("systemd is required for the Wings service. This host does not appear to use systemd.")
    saved = backup(WINGS_UNIT)
    if saved:
        detail(f"Backup: {saved}")
    write_file(WINGS_UNIT, UNIT_TEMPLATE, 0o644)
    run(["systemctl", "daemon-reload"])
    run(["systemctl", "enable", "wings"], check=False)
    ok("wings.service installed")


def start_wings() -> None:
    step("Starting Wings")
    run(["systemctl", "restart", "wings"], check=False)
    for _ in range(20):
        probe = run(["systemctl", "is-active", "wings"], check=False, timeout=10)
        if (probe.stdout or "").strip() == "active":
            ok("Wings is running")
            return
        time.sleep(1)
    tail = run(["journalctl", "-u", "wings", "-n", "40", "--no-pager"], check=False, timeout=20)
    say("")
    fail("Wings did not start. Last log lines:")
    say((tail.stdout or tail.stderr or "").strip()[-4000:])
    raise SystemExit(1)


def open_firewall(daemon_port: int, sftp_port: int, game_ports: bool, allocations: str) -> None:
    step("Firewall")
    opened = False
    specs = [item.strip() for item in allocations.split(",") if item.strip()]
    if have("ufw"):
        status = run(["ufw", "status"], check=False, timeout=20)
        if "Status: active" in (status.stdout or ""):
            for port in (daemon_port, sftp_port):
                run(["ufw", "allow", f"{port}/tcp"], check=False)
            if game_ports:
                for spec in specs:
                    ufw_spec = spec.replace("-", ":")
                    for proto in ("tcp", "udp"):
                        run(["ufw", "allow", f"{ufw_spec}/{proto}"], check=False)
            opened = True
            ok(f"Opened TCP {daemon_port} and {sftp_port} (VPS API uses {daemon_port})")
    if have("firewall-cmd"):
        status = run(["firewall-cmd", "--state"], check=False, timeout=20)
        if "running" in (status.stdout or ""):
            for port in (daemon_port, sftp_port):
                run(["firewall-cmd", "--permanent", f"--add-port={port}/tcp"], check=False)
            if game_ports:
                for spec in specs:
                    for proto in ("tcp", "udp"):
                        run(["firewall-cmd", "--permanent", f"--add-port={spec}/{proto}"], check=False)
            run(["firewall-cmd", "--reload"], check=False)
            opened = True
            ok(f"Opened TCP {daemon_port} and {sftp_port} (VPS API uses {daemon_port})")
    if not opened:
        detail("No active ufw/firewalld detected. Open the daemon port and SFTP port in your provider firewall; the VPS API uses the daemon port.")


def vps_helper_group() -> str:
    for candidate in ("www-data", "nginx", "apache"):
        probe = run(["getent", "group", candidate], check=False, timeout=10)
        if probe.returncode == 0:
            return candidate
    return "root"


def vps_packages() -> List[str]:
    apt = have("apt-get")
    if apt:
        packages = []
        if not have("qemu-system-x86_64"):
            packages.append("qemu-system-x86")
        if not have("qemu-img"):
            packages.append("qemu-utils")
        if not (have("genisoimage") or have("mkisofs") or have("xorriso")):
            packages.append("genisoimage")
        packages.append("ovmf")
        if not Path("/usr/share/novnc/vnc_lite.html").is_file():
            packages.append("novnc")
        if not have("websockify"):
            packages.append("websockify")
        if not have("ssh"):
            packages.append("openssh-client")
        if not have("sshpass"):
            packages.append("sshpass")
        if not have("mount") or not have("losetup") or not have("sfdisk"):
            packages.append("util-linux")
        return packages

    if have("dnf") or have("yum"):
        packages = ["qemu-kvm", "qemu-img", "genisoimage", "edk2-ovmf"]
        if not Path("/usr/share/novnc/vnc_lite.html").is_file():
            packages.append("novnc")
        if not have("websockify"):
            packages.append("python3-websockify")
        if not have("sshpass"):
            packages.append("sshpass")
        return packages

    return []


def install_vps_packages() -> None:
    if have("modprobe"):
        run(["modprobe", "nbd"], check=False, timeout=30)
    packages = vps_packages()
    if not packages:
        detail("QEMU, OVMF, noVNC and websockify are already available.")
        return
    if have("apt-get"):
        detail("apt-get install " + " ".join(packages))
        env = {"DEBIAN_FRONTEND": "noninteractive"}
        run(["apt-get", "update", "-qq"], env=env, check=False, timeout=300)
        run(["apt-get", "install", "-y", "--no-install-recommends"] + packages, env=env,
            check=False, timeout=900)
    else:
        detail(("dnf" if have("dnf") else "yum") + " install " + " ".join(packages))
        run([("dnf" if have("dnf") else "yum"), "install", "-y"] + packages, check=False, timeout=900)


def fetch_helper_file(name: str, panel_url: Optional[str], insecure: bool) -> str:
    local_candidates = [
        Path(__file__).resolve().parent / "scripts" / name,
        Path(__file__).resolve().parent / name,
        Path("/var/www/venom/scripts") / name,
    ]
    for candidate in local_candidates:
        if candidate.is_file():
            return candidate.read_text(encoding="utf-8")

    if panel_url:
        url = panel_url.rstrip("/") + HELPER_DOWNLOAD_PATH + name
        code, _, body = http_request("GET", url, timeout=60, insecure=insecure)
        if code == 200 and body.strip():
            return body

    die(f"Could not find {name}. Put it next to agent.py or make the panel reachable at {panel_url}.")


def write_api_token(token: Optional[str]) -> None:
    """Mirror the panel node token so the panel can call this node's VPS API."""
    if not token:
        warn("No node token was available; the remote VPS API stays disabled until you rerun the installer.")
        return

    target = Path("/etc/venom/vps-api.token")
    target.parent.mkdir(parents=True, exist_ok=True)
    os.chmod(target.parent, 0o700)
    write_file(target, token.strip() + "\n", 0o600)
    detail(f"Node API token written to {target}")


def install_vps_helper(panel_url: Optional[str] = None, insecure: bool = False,
                       token: Optional[str] = None) -> None:
    step("Installing the Venom VPS helper (QEMU virtual machines)")
    if platform.machine().lower() not in ("x86_64", "amd64"):
        warn("The VPS helper currently targets x86_64 hosts; skipping on this architecture.")

        return

    install_vps_packages()
    sources = {name: fetch_helper_file(name, panel_url, insecure) for name in HELPER_FILES}

    HELPER_DIR.mkdir(parents=True, exist_ok=True)
    os.chmod(HELPER_DIR, 0o755)
    write_file(HELPER_BIN, sources["venom-vpsd.py"], 0o755)
    write_file(HELPER_UNIT, sources["venom-vpsd.service"], 0o644)
    write_file(HELPER_VNC_UNIT, sources["venom-vnc.service"], 0o644)
    detail(f"{HELPER_BIN}")
    detail(f"{HELPER_UNIT}")
    detail(f"{HELPER_VNC_UNIT}")

    group = vps_helper_group()
    directories = {
        # The unit uses ReadWritePaths=/etc/venom; it must exist before the
        # service starts or systemd aborts with 226/NAMESPACE.
        Path("/etc/venom"): (0o700, "root"),
        Path("/var/lib/venom/vps"): (0o755, "root"),
        Path("/var/lib/venom/vps/requests"): (0o770, group),
        Path("/var/lib/venom/vps/status"): (0o755, "root"),
        Path("/var/lib/venom/vps/instances"): (0o700, "root"),
        Path("/var/lib/venom/vps/images"): (0o700, "root"),
        Path("/var/lib/venom/vps/vnc-tokens"): (0o770, group),
        Path("/var/lib/venom/vps/node-console-tokens"): (0o770, group),
    }
    for directory, (mode, owner_group) in directories.items():
        directory.mkdir(parents=True, exist_ok=True)
        os.chmod(directory, mode)
        run(["chown", f"root:{owner_group}", str(directory)], check=False, timeout=15)

    write_api_token(token)

    run(["systemctl", "daemon-reload"], check=False)
    run(["systemctl", "enable", "--now", "venom-vpsd"], check=False)
    run(["systemctl", "enable", "--now", "venom-vnc"], check=False)
    run(["systemctl", "restart", "venom-vpsd"], check=False)
    run(["systemctl", "restart", "venom-vnc"], check=False)

    for _ in range(10):
        state = Path("/var/lib/venom/vps/capabilities.json")
        if state.is_file():
            try:
                data = json.loads(state.read_text(encoding="utf-8"))
                ok(f"VPS helper {data.get('version', '')} is running".strip())
                accel = "KVM" if data.get("kvm") else "noKVM / TCG"
                detail(f"Acceleration: {accel}")
                return
            except (OSError, json.JSONDecodeError):
                pass
        time.sleep(1)

    warn("The VPS helper was installed but did not report capabilities yet.")
    detail("Check: systemctl status venom-vpsd   /   journalctl -u venom-vpsd -n 50")


def wings_health(port: int, token: Optional[str], insecure: bool = False) -> Optional[Dict[str, Any]]:
    if not token:
        return None
    url = f"http://127.0.0.1:{port}/api/system"
    for _ in range(15):
        try:
            code, parsed, _ = http_request("GET", url, token=token, timeout=5, insecure=insecure)
            if code == 200 and isinstance(parsed, dict):
                return parsed
        except Exception:  # noqa: BLE001
            pass
        time.sleep(1)
    return None


def health_check(port: int, secure: bool = False) -> None:
    step("Health check")
    token, _, _ = extract_token_from_config(CONFIG_FILE)
    system = wings_health(port, token)
    if system is None:
        warn("Wings is running but the local API health check did not answer yet.")
        detail("Check: systemctl status wings   /   journalctl -u wings -n 50")
        return
    version = system.get("version") or system.get("wings_version") or "unknown"
    ok(f"Wings API is answering (version {version})")
    docker = run(["docker", "info", "--format", "{{.ServerVersion}}"], check=False, timeout=20)
    if docker.returncode == 0:
        ok(f"Docker engine {docker.stdout.strip()} is ready")
    else:
        warn("Docker is not answering; game servers will not start.")


def load_state() -> Dict[str, Any]:
    if not STATE_FILE.is_file():
        return {}
    try:
        value = json.loads(STATE_FILE.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError):
        return {}
    return value if isinstance(value, dict) else {}


def save_state(panel_url: Optional[str], node_id: Optional[int], fqdn: Optional[str],
               daemon_port: int, sftp_port: int, wings_version: Optional[str]) -> None:
    state = {}
    if STATE_FILE.is_file():
        try:
            state = json.loads(STATE_FILE.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            state = {}
    state.update({
        "panel_url": panel_url or state.get("panel_url"),
        "node_id": node_id if node_id is not None else state.get("node_id"),
        "fqdn": fqdn or state.get("fqdn"),
        "daemon_port": daemon_port,
        "sftp_port": sftp_port,
        "wings_version": wings_version or state.get("wings_version"),
        "agent_version": AGENT_VERSION,
        "updated_at": int(time.time()),
    })
    write_file(STATE_FILE, json.dumps(state, indent=2) + "\n", 0o600)


def print_summary(panel_url: Optional[str], node_id: Optional[int], fqdn: Optional[str],
                  daemon_port: int, sftp_port: int) -> None:
    say("")
    say(_c("Venom node is ready.", "1;32"))
    if panel_url:
        detail(f"Panel:        {panel_url}")
    if node_id:
        detail(f"Node id:      {node_id}")
    if fqdn:
        detail(f"Node address: http://{fqdn}:{daemon_port}")
    detail(f"Daemon port:  {daemon_port} (TCP)")
    detail(f"SFTP port:    {sftp_port} (TCP)")
    detail(f"Config:       {CONFIG_FILE} (0600)")
    detail(f"Service:      systemctl status wings")
    detail(f"Logs:         journalctl -u wings -f")
    say("")
    say("Open Admin -> Nodes in the panel; the node should show as connected.")
    say("For Minecraft, create allocations for the game ports (e.g. 25565).")


# ---------------------------------------------------------------------------
# Panel API based configuration
# ---------------------------------------------------------------------------
def api_base(panel_url: str) -> str:
    return panel_url.rstrip("/") + "/api/application"


def find_location(panel_url: str, api_key: str, insecure: bool) -> int:
    data = api_call(api_base(panel_url), "GET", "/locations", api_key, insecure=insecure)
    items = data.get("data", []) if isinstance(data, dict) else []
    if not items:
        if not ask_yes_no("The panel has no locations. Create a 'Venom Nodes' location now?", default=True):
            die("Create a location in Admin -> Locations first, then re-run the agent.")
        created = api_call(
            api_base(panel_url), "POST", "/locations", api_key,
            {"short": "venom", "long": "Venom Nodes"}, insecure=insecure,
        )
        location_id = int((created or {}).get("attributes", {}).get("id", 0))
        if location_id <= 0:
            die("The panel did not return the new location id.")
        ok(f"Created location #{location_id}")
        return location_id

    if len(items) == 1:
        item = items[0]["attributes"]
        ok(f"Using location {item.get('short')} (#{item.get('id')})")
        return int(item["id"])

    choices = [f"{item['attributes'].get('long')} (#{item['attributes'].get('id')})" for item in items]
    index = ask_choice("Choose a location for this node:", choices)
    return int(items[index - 1]["attributes"]["id"])


def allocatable_ip(fqdn: str) -> str:
    """Allocations must be a literal IP (a DNS name resolves to a CDN, not the node)."""
    value = fqdn.strip().strip("[]")
    try:
        ipaddress.ip_address(value)
        return value
    except ValueError:
        return detect_public_ip()


def create_node(panel_url: str, api_key: str, args: argparse.Namespace,
                insecure: bool) -> Tuple[int, str, int, int]:
    step("Creating the node in the panel")
    location_id = args.location_id or find_location(panel_url, api_key, insecure)
    node_name = args.node_name or ask("Node name", default=f"Venom {socket.gethostname()}")
    fqdn = args.fqdn or ask("Node public IP or hostname (the panel connects to this)", default=detect_public_ip())
    memory = detect_memory_mib()
    disk = detect_disk_mib()
    daemon_port = args.daemon_port or DEFAULT_DAEMON_PORT
    sftp_port = args.sftp_port or DEFAULT_SFTP_PORT

    detail(f"Memory: {memory} MiB, disk: {disk} MiB, daemon: {daemon_port}, sftp: {sftp_port}")
    payload = {
        "name": node_name,
        "description": f"Provisioned by Venom agent on {socket.gethostname()}",
        "location_id": int(location_id),
        "public": True,
        "fqdn": fqdn,
        "scheme": "http",
        "behind_proxy": False,
        "maintenance_mode": False,
        "memory": memory,
        "memory_overallocate": 0,
        "disk": disk,
        "disk_overallocate": 0,
        "upload_size": 100,
        "daemon_listen": daemon_port,
        "daemon_sftp": sftp_port,
        "daemon_base": str(DATA_DIR),
        # The panel reaches the real-VPS API on the same public port as Wings.
        "vps_api_port": daemon_port,
        "vps_api_scheme": "http",
    }
    created = api_call(api_base(panel_url), "POST", "/nodes", api_key, payload, insecure=insecure)
    attributes = created.get("attributes", {}) if isinstance(created, dict) else {}
    node_id = int(attributes.get("id", 0))
    if node_id <= 0:
        die("The panel did not return the new node id.")
    ok(f"Created node '{node_name}' (#{node_id}) at http://{fqdn}:{daemon_port}")

    allocations = args.allocations or DEFAULT_ALLOCATIONS
    if not re.match(r"^[0-9,\-]+$", allocations):
        warn(f"Skipping invalid allocations value: {allocations}")
    else:
        try:
            api_call(
                api_base(panel_url), "POST", f"/nodes/{node_id}/allocations", api_key,
                {"ip": allocatable_ip(fqdn), "ports": allocations.split(",")}, insecure=insecure,
            )
            ok(f"Added allocations: {allocations}")
        except RuntimeError as exc:
            warn(f"Could not add allocations automatically: {exc}")
            detail("Add them in Admin -> Nodes -> Allocations.")
    return node_id, fqdn, daemon_port, sftp_port


def ensure_vps_api_port(panel_url: str, api_key: str, node_id: int,
                        daemon_port: int, insecure: bool) -> None:
    """Keep the real-VPS API on the same public port as Wings.

    Older nodes created by hand in the panel keep the legacy 8787 default.
    The agent installs nginx on the daemon port, so both game servers and VPS
    only work when the panel calls that same port for the VPS helper.
    """
    try:
        api_call(api_base(panel_url), "PATCH", f"/nodes/{node_id}", api_key,
                 {"vps_api_port": daemon_port, "vps_api_scheme": "http"},
                 insecure=insecure)
        ok(f"Node #{node_id}: VPS API set to port {daemon_port}.")
    except Exception as exc:  # non-fatal: manual nodes may use a legacy port
        warn(f"Could not set VPS API port on node #{node_id}: {exc}")


def fetch_node_config(panel_url: str, api_key: str, node_id: int,
                      insecure: bool) -> Dict[str, Any]:
    step(f"Fetching the configuration for node #{node_id}")
    config = api_call(
        api_base(panel_url), "GET", f"/nodes/{node_id}/configuration", api_key,
        insecure=insecure,
    )
    if not isinstance(config, dict) or not config.get("uuid") or not config.get("token"):
        die("The panel returned an unexpected node configuration.")
    ok("Received the node configuration (token hidden)")
    return config


def ensure_allocations(panel_url: str, api_key: str, node_id: int,
                       fqdn: str, args: argparse.Namespace, insecure: bool) -> None:
    try:
        data = api_call(api_base(panel_url), "GET", f"/nodes/{node_id}/allocations", api_key, insecure=insecure)
    except RuntimeError:
        return
    items = data.get("data", []) if isinstance(data, dict) else []
    if items:
        return
    allocations = args.allocations or DEFAULT_ALLOCATIONS
    if not re.match(r"^[0-9,\-]+$", allocations):
        return
    try:
        api_call(
            api_base(panel_url), "POST", f"/nodes/{node_id}/allocations", api_key,
            {"ip": allocatable_ip(fqdn), "ports": allocations.split(",")}, insecure=insecure,
        )
        ok(f"Added default allocations: {allocations}")
    except RuntimeError as exc:
        warn(f"Could not add allocations automatically: {exc}")


# ---------------------------------------------------------------------------
# Wizard
# ---------------------------------------------------------------------------
def read_config_file(path: str) -> str:
    try:
        return Path(path).read_text(encoding="utf-8")
    except OSError as exc:
        die(f"Could not read {path}: {exc}")


def read_pasted_config() -> str:
    say("")
    say("Paste the full config.yml from Admin -> Nodes -> Configuration.")
    say("Finish with a line containing only EOF, or press Ctrl-D.")
    lines: List[str] = []
    eof = False
    while True:
        try:
            line = input()
        except EOFError:
            eof = True
            break
        if line.strip() == "EOF":
            eof = True
            break
        lines.append(line)
    text = "\n".join(lines).strip()
    if not text:
        die("No configuration was pasted.")
    if not eof:
        warn("Input ended without EOF; using what was received.")
    return text + "\n"


def gather_manual_config(panel_url: str, fqdn: Optional[str] = None,
                         daemon_port: Optional[int] = None,
                         sftp_port: Optional[int] = None) -> Dict[str, Any]:
    step("Manual node details")
    say("Find these in the panel: Admin -> Nodes -> your node -> Configuration.")
    uuid = ask("Node UUID", required=True)
    token_id = ask("Token ID", required=True)
    token = ask_secret("Token")
    fqdn = fqdn or ask("Node public IP or hostname", default=detect_public_ip())
    daemon_port = daemon_port or int(ask("Daemon port", default=str(DEFAULT_DAEMON_PORT)))
    sftp_port = sftp_port or int(ask("SFTP port", default=str(DEFAULT_SFTP_PORT)))
    data_dir = ask("Data directory", default=str(DATA_DIR))
    return {
        "debug": False,
        "uuid": uuid,
        "token_id": token_id,
        "token": token,
        "api": {
            "host": "0.0.0.0",
            "port": daemon_port,
            "ssl": {
                "enabled": False,
                "cert": f"/etc/letsencrypt/live/{fqdn}/fullchain.pem",
                "key": f"/etc/letsencrypt/live/{fqdn}/privkey.pem",
            },
            "upload_limit": 1024,
        },
        "system": {
            "data": data_dir,
            "sftp": {"bind_port": sftp_port},
        },
        "allowed_mounts": [],
        "remote": panel_url,
    }


def gather_config(args: argparse.Namespace) -> Tuple[Optional[Dict[str, Any]], Optional[str],
                                                     Optional[int], Optional[str], int, int, Optional[str]]:
    """Returns (config, panel_url, node_id, fqdn, daemon_port, sftp_port, pasted_config)."""
    state: Dict[str, Any] = {}
    if STATE_FILE.is_file():
        try:
            state = json.loads(STATE_FILE.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            state = {}

    if args.config_file:
        return (None, args.panel_url, args.node_id, args.fqdn,
                args.daemon_port or DEFAULT_DAEMON_PORT,
                args.sftp_port or DEFAULT_SFTP_PORT, None)

    panel_url = args.panel_url or state.get("panel_url")
    if not panel_url:
        panel_url = ask("Panel URL (e.g. https://panel.example.com)", required=True)
    try:
        panel_url = normalize_panel_url(panel_url)
    except ValueError as exc:
        die(str(exc))

    daemon_port = int(args.daemon_port or state.get("daemon_port") or DEFAULT_DAEMON_PORT)
    sftp_port = int(args.sftp_port or state.get("sftp_port") or DEFAULT_SFTP_PORT)

    if args.token and args.node_uuid and args.token_id:
        fqdn = args.fqdn or ask("Node public IP or hostname", default=detect_public_ip())
        config = gather_manual_config_values(panel_url, args.node_uuid, args.token_id, args.token,
                                             fqdn, daemon_port, sftp_port)
        return config, panel_url, None, fqdn, daemon_port, sftp_port, None

    mode = 1
    if not (args.api_key or args.node_id):
        say("")
        say("How should this agent configure the node?")
        mode = ask_choice("Choose an option:", [
            "Automatic (recommended) - panel URL + Application API key",
            "Manual - node UUID, token id and token from the panel",
            "Paste an existing config.yml",
        ], default=1)

    if mode == 3:
        text = read_pasted_config()
        return None, panel_url, None, None, daemon_port, sftp_port, text

    if mode == 2:
        fqdn = args.fqdn or ask("Node public IP or hostname", default=detect_public_ip())
        config = gather_manual_config(panel_url, fqdn=fqdn, daemon_port=daemon_port, sftp_port=sftp_port)
        return config, panel_url, None, fqdn, daemon_port, sftp_port, None

    # Automatic mode
    api_key = args.api_key or ask_secret("Application API key (ptla_... or ptlc_...)")
    node_id = args.node_id
    if not node_id and not args.create_node:
        raw = ask("Existing node id (leave empty to create a new node)", allow_empty=True)
        if raw:
            node_id = int(raw)
        else:
            args.create_node = True

    if args.create_node:
        node_id, fqdn, daemon_port, sftp_port = create_node(panel_url, api_key, args, args.insecure)
    else:
        if not node_id:
            die("A node id is required.")
        node_id = int(node_id)
        fqdn = args.fqdn or state.get("fqdn") or detect_public_ip()
        ensure_allocations(panel_url, api_key, node_id, fqdn, args, args.insecure)

    # Agent nodes expose Wings and the VPS helper through one public port.
    # Repair the panel field even when an existing node id was supplied.
    ensure_vps_api_port(panel_url, api_key, int(node_id), daemon_port, args.insecure)
    config = fetch_node_config(panel_url, api_key, int(node_id), args.insecure)
    return config, panel_url, int(node_id), fqdn, daemon_port, sftp_port, None


def gather_manual_config_values(panel_url: str, uuid: str, token_id: str, token: str,
                                fqdn: str, daemon_port: int, sftp_port: int) -> Dict[str, Any]:
    return {
        "debug": False,
        "uuid": uuid,
        "token_id": token_id,
        "token": token,
        "api": {
            "host": "0.0.0.0",
            "port": daemon_port,
            "ssl": {
                "enabled": False,
                "cert": f"/etc/letsencrypt/live/{fqdn}/fullchain.pem",
                "key": f"/etc/letsencrypt/live/{fqdn}/privkey.pem",
            },
            "upload_limit": 1024,
        },
        "system": {"data": str(DATA_DIR), "sftp": {"bind_port": sftp_port}},
        "allowed_mounts": [],
        "remote": panel_url,
    }


# ---------------------------------------------------------------------------
# Commands
# ---------------------------------------------------------------------------
def command_install(args: argparse.Namespace) -> int:
    say(_c(f"Venom Node Agent {AGENT_VERSION}", "1;35"))
    say(f"Host: {distro_name()} / {platform.machine()} / Python {platform.python_version()}")
    say(f"Memory: {detect_memory_mib()} MiB · Disk free: {detect_disk_mib()} MiB")

    # Ask for root before the wizard so sudo does not restart the questions.
    require_root(args)

    # Return before gather_config(): with --create-node that path calls the
    # panel Application API and would create a real node during a dry run.
    if args.dry_run:
        step("Dry run - no changes were made")
        if args.config_file:
            detail(f"Would install the config from {args.config_file}")
        elif args.panel_url or args.api_key or args.create_node or args.node_id:
            detail("Would fetch the generated Wings configuration")
        else:
            detail("Would ask for the Wings configuration")
        detail("Would install Docker, Wings and wings.service")
        if not args.no_vps:
            detail("Would install the VPS helper (QEMU, OVMF, noVNC) and venom-vpsd")
        detail("Would open TCP 8080 and 2022 (VPS API also on 8080)")
        return 0

    config, panel_url, node_id, fqdn, daemon_port, sftp_port, pasted = gather_config(args)

    install_packages()
    install_docker(args)
    prepare_user_and_dirs()
    download_wings(args.wings_version, args.insecure, force=args.force)
    install_unit()

    if args.config_file:
        write_config_from_text(read_config_file(args.config_file), force=args.force)
    elif config is not None:
        write_config_from_dict(config, force=args.force)
    elif pasted:
        write_config_from_text(pasted, force=args.force)
    else:
        die("No Wings configuration was provided.")

    configure_unified_port(daemon_port)
    start_wings()
    if not args.no_vps:
        node_token = (config or {}).get("token") if isinstance(config, dict) else None
        if not node_token and CONFIG_FILE.is_file():
            node_token = extract_token_from_config(CONFIG_FILE)[0]
        install_vps_helper(panel_url, args.insecure, node_token)
    open_firewall(daemon_port, sftp_port, args.open_game_ports,
                  args.allocations or DEFAULT_ALLOCATIONS)
    health_check(daemon_port)
    save_state(panel_url, node_id, fqdn, daemon_port, sftp_port, args.wings_version)
    print_summary(panel_url, node_id, fqdn, daemon_port, sftp_port)
    log("node installed successfully")
    return 0


def command_vps_helper(args: argparse.Namespace) -> int:
    say(_c(f"Venom Node Agent {AGENT_VERSION} - VPS helper", "1;35"))
    require_root(args)

    panel_url = args.panel_url
    if not panel_url:
        panel_url = load_state().get("panel_url")
    if panel_url:
        try:
            panel_url = normalize_panel_url(panel_url)
        except ValueError as exc:
            die(str(exc))

    if args.dry_run:
        step("Dry run - no changes were made")
        detail("Would install QEMU, OVMF, noVNC and websockify")
        detail("Would install /usr/local/lib/venom/venom-vpsd.py")
        detail("Would enable venom-vpsd.service and venom-vnc.service")

        return 0

    install_vps_helper(panel_url, args.insecure,
                       extract_token_from_config(CONFIG_FILE)[0] if CONFIG_FILE.is_file() else None)
    log("VPS helper installed")

    return 0


def command_status(args: argparse.Namespace) -> int:
    say(_c(f"Venom Node Agent {AGENT_VERSION} - status", "1;35"))
    say("")
    if CONFIG_FILE.is_file():
        token, uuid, port = extract_token_from_config(CONFIG_FILE)
        ok(f"Config: {CONFIG_FILE}")
        detail(f"Node UUID: {uuid or 'unknown'}")
        detail(f"Token: {mask(token or '')}")
        if port:
            detail(f"Daemon port: {port}")
    else:
        warn("No Wings config found yet. Run: sudo python3 agent.py")

    if have("systemctl"):
        active = run(["systemctl", "is-active", "wings"], check=False, timeout=10)
        detail(f"wings.service: {(active.stdout or 'unknown').strip()}")
    if WINGS_BIN.is_file():
        probe = run([str(WINGS_BIN), "version"], check=False, timeout=20)
        version = (probe.stdout or probe.stderr).strip().splitlines()
        version_text = version[0].strip() if version else "unknown"
        if version_text.lower().startswith("wings "):
            version_text = version_text[6:].strip()
        if version_text.lower().startswith("vv"):
            version_text = version_text[1:]
        detail(f"Wings: {version_text or 'unknown'}")
    if have("docker"):
        info = run(["docker", "info", "--format", "{{.ServerVersion}}"], check=False, timeout=15)
        if info.returncode == 0:
            detail(f"Docker: {info.stdout.strip()}")
        else:
            warn("Docker is not answering")
    if STATE_FILE.is_file():
        try:
            state = json.loads(STATE_FILE.read_text(encoding="utf-8"))
            detail(f"Panel: {state.get('panel_url', 'unknown')} (node #{state.get('node_id', '?')})")
        except (OSError, json.JSONDecodeError):
            pass
    if CONFIG_FILE.is_file():
        token, _, port = extract_token_from_config(CONFIG_FILE)
        system = wings_health(port or DEFAULT_DAEMON_PORT, token)
        if system:
            ok(f"Local API healthy (version {system.get('version', 'unknown')})")
        else:
            warn("Local Wings API did not answer")
    helper_state = Path("/var/lib/venom/vps/capabilities.json")
    if helper_state.is_file():
        try:
            data = json.loads(helper_state.read_text(encoding="utf-8"))
            detail(f"VPS helper: {data.get('version', 'unknown')} · {'KVM' if data.get('kvm') else 'noKVM / TCG'}")
        except (OSError, json.JSONDecodeError):
            warn("VPS helper state is unreadable")
    else:
        detail("VPS helper: not installed (run: sudo python3 agent.py vps-helper)")
    return 0


def command_update(args: argparse.Namespace) -> int:
    require_root(args)
    if args.dry_run:
        say("Dry run: would download the latest Wings binary and restart the service.")
        return 0
    download_wings(args.wings_version, args.insecure, force=True)
    if CONFIG_FILE.is_file():
        # Refresh the single-port nginx template so VPS console routes and
        # helper routes stay in sync with the current agent version.
        state = load_state()
        public_port = int(args.daemon_port or state.get("daemon_port") or DEFAULT_DAEMON_PORT)
        # Never reuse the internal Wings port as the public nginx port.
        if public_port == INTERNAL_DAEMON_PORT:
            public_port = DEFAULT_DAEMON_PORT
        configure_unified_port(public_port)
    if systemd_available():
        run(["systemctl", "restart", "wings"], check=False)
        time.sleep(2)
        active = run(["systemctl", "is-active", "wings"], check=False, timeout=10)
        if (active.stdout or "").strip() == "active":
            ok("Wings restarted")
        else:
            warn("Wings did not report active; check: journalctl -u wings -n 50")
    _, _, port = extract_token_from_config(CONFIG_FILE)
    if not args.no_vps:
        state = load_state()
        node_token, _, _ = extract_token_from_config(CONFIG_FILE)
        install_vps_helper(state.get("panel_url"), args.insecure, node_token)
    health_check(port or DEFAULT_DAEMON_PORT)
    return 0


def command_restart(args: argparse.Namespace) -> int:
    require_root(args)
    run(["systemctl", "restart", "wings"], check=False)
    time.sleep(2)
    active = run(["systemctl", "is-active", "wings"], check=False, timeout=10)
    if (active.stdout or "").strip() == "active":
        ok("Wings restarted")
        return 0
    fail("Wings is not active")
    run(["journalctl", "-u", "wings", "-n", "40", "--no-pager"], check=False, capture=False)
    return 1


def command_logs(args: argparse.Namespace) -> int:
    if not have("journalctl"):
        die("journalctl is not available on this host.")
    lines = str(args.lines or 200)
    run(["journalctl", "-u", "wings", "-n", lines, "--no-pager", "-f" if args.follow else "--no-pager"],
        check=False, capture=False)
    return 0


def command_config(args: argparse.Namespace) -> int:
    require_root(args)
    if not WINGS_BIN.is_file():
        die("Wings is not installed yet. Run: sudo python3 agent.py")
    config, panel_url, node_id, fqdn, daemon_port, sftp_port, pasted = gather_config(args)
    if args.dry_run:
        say("Dry run: would refresh /etc/pterodactyl/config.yml")
        return 0
    if args.config_file:
        write_config_from_text(read_config_file(args.config_file), force=args.force)
    elif config is not None:
        write_config_from_dict(config, force=True)
    elif pasted:
        write_config_from_text(pasted, force=True)
    else:
        die("Provide a config file or use automatic/manual mode.")
    run(["systemctl", "restart", "wings"], check=False)
    time.sleep(2)
    health_check(daemon_port)
    save_state(panel_url, node_id, fqdn, daemon_port, sftp_port, args.wings_version)
    return 0


def command_uninstall(args: argparse.Namespace) -> int:
    require_root(args)
    if not args.yes and not ask_yes_no("Stop and remove the Wings service?", default=False):
        say("Aborted.")
        return 0
    if systemd_available():
        run(["systemctl", "disable", "--now", "wings"], check=False)
    if WINGS_UNIT.is_file():
        WINGS_UNIT.unlink(missing_ok=True)
        run(["systemctl", "daemon-reload"], check=False)
    if WINGS_BIN.is_file():
        WINGS_BIN.unlink(missing_ok=True)
    ok("Wings service and binary removed")
    detail(f"Config kept at {CONFIG_FILE}")
    detail(f"Data kept at {DATA_DIR}")
    if args.purge:
        CONFIG_FILE.unlink(missing_ok=True)
        STATE_FILE.unlink(missing_ok=True)
        warn("Config and agent state purged; game data was left in place.")
    return 0


# ---------------------------------------------------------------------------
# Panel client commands (VPS, servers, users, nodes)
# ---------------------------------------------------------------------------
def state_value(key: str, default: Any = None) -> Any:
    return load_state().get(key, default)


def is_ip(value: str) -> bool:
    try:
        ipaddress.ip_address(value.strip().strip("[]"))
        return True
    except ValueError:
        return False


def resolve_panel(args: argparse.Namespace, need: str = "any") -> Tuple[str, str]:
    panel_url = getattr(args, "panel_url", None) or state_value("panel_url")
    if not panel_url:
        panel_url = ask("Panel URL", required=True)
    panel_url = normalize_panel_url(str(panel_url))

    key = (
        getattr(args, "client_key", None)
        or getattr(args, "api_key", None)
        or os.environ.get("VENOM_API_KEY")
        or ""
    ).strip()
    if not key:
        key = ask_secret("Panel API key (ptla_… application or ptlc_… client)")
    if not key:
        die("An API key is required for this command.")

    if need == "client" and not key.startswith("ptlc_"):
        die("VPS commands need a client API key (ptlc_…) from Account -> API Credentials.")
    if need == "application" and not key.startswith("ptla_"):
        die("This command needs an Application API key (ptla_…) from Admin -> Application API.")
    return panel_url, key


def print_json(data: Any) -> None:
    say(json.dumps(data, indent=2, sort_keys=False))


def command_vps(args: argparse.Namespace) -> int:
    panel_url, key = resolve_panel(args, "client")
    base = panel_url + "/api/client"
    action = (args.vps_action or "list").lower()

    if action in ("list", "ls", "catalog"):
        data = api_call(base, "GET", "/vps", key, insecure=args.insecure)
        if args.json:
            print_json(data)
            return 0
        caps = data.get("capabilities", {})
        quota = data.get("quota", {})
        say(_c("Panel VPS", "1;35"))
        detail(f"Node: {caps.get('accel', '?')} acceleration · {caps.get('cpus', '?')} vCPU · "
               f"{caps.get('memory_mb', '?')} MB RAM · {caps.get('disk_free_gb', '?')} GB free")
        detail(f"Quota: {quota.get('used_instances', 0)}/{quota.get('max_instances', '?')} VMs · "
               f"{quota.get('used_memory_mb', 0)}/{quota.get('max_memory_mb', '?')} MB · "
               f"{quota.get('used_disk_gb', 0)}/{quota.get('max_disk_gb', '?')} GB")
        images = ", ".join(item.get("key", "?") for item in data.get("images", []))
        plans = ", ".join(item.get("key", "?") for item in data.get("plans", []))
        detail(f"Images: {images or '-'}")
        detail(f"Plans:  {plans or '-'}")
        instances = data.get("instances", [])
        if not instances:
            say("")
            say("No VPS yet. Deploy one with: agent.py vps create --name web-01 --plan starter --image debian-12")
            return 0
        say("")
        for item in instances:
            port = item.get("ssh_port") or item.get("rdp_port") or "-"
            say(f"  {item.get('name', '?')}  [{item.get('state', '?')}]  {item.get('os', '?')}  "
                f"{item.get('memory_mb', '?')} MB / {item.get('vcpu', '?')} vCPU / {item.get('disk_gb', '?')} GB  "
                f"port {port}")
            detail(f"uuid: {item.get('uuid')}  host: {item.get('hostname')}")
            if item.get("error"):
                warn(f"error: {item['error']}")
        return 0

    if action in ("create", "deploy"):
        name = (args.name or "").strip() or ask("VPS name", required=True)
        plan = (args.plan or "").strip() or ask("Plan key", default="starter")
        image = (args.image or "").strip() or ask("Image key", default="debian-12")
        payload: Dict[str, Any] = {"name": name, "plan": plan, "image": image}
        hostname = (args.hostname or "").strip()
        if hostname:
            payload["hostname"] = hostname
        if args.ssh_key_file:
            payload["ssh_key"] = read_config_file(args.ssh_key_file).strip()
        elif args.ssh_key:
            payload["ssh_key"] = args.ssh_key.strip()
        if args.password:
            payload["password"] = args.password
        data = api_call(base, "POST", "/vps", key, payload=payload, insecure=args.insecure,
                        allow=(200, 201, 202))
        if args.json:
            print_json(data)
        else:
            ok(f"Deployment queued for {name}")
            detail(f"Operation: {data.get('operation')}")
            detail(f"UUID:      {data.get('uuid')}")
            say("Track it with: agent.py vps status --operation " + str(data.get("operation")))
        return 0

    if action in ("status", "operation"):
        operation = (args.operation or "").strip()
        if not operation:
            die("Pass the operation id with --operation.")
        data = api_call(base, "GET", f"/vps/operations/{urllib.parse.quote(operation)}", key,
                        insecure=args.insecure)
        if args.json:
            print_json(data)
        else:
            say(f"Operation {operation}: {data.get('message') or data.get('state')}")
            if data.get("done"):
                (ok if data.get("ok") else fail)("Completed" if data.get("ok") else str(data.get("error")))
                result = data.get("result") or {}
                if result:
                    detail("Result: " + json.dumps(result))
        return 0

    if action in ("rename",):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        name = (args.name or "").strip() or ask("New VPS name", required=True)
        data = api_call(base, "PATCH", f"/vps/{urllib.parse.quote(uuid)}", key,
                        payload={"name": name}, insecure=args.insecure)
        if args.json:
            print_json(data)
        else:
            ok(f"Renamed to {data.get('instance', {}).get('name', name)}")
        return 0

    if action in ("show", "info"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        data = api_call(base, "GET", f"/vps/{urllib.parse.quote(uuid)}", key, insecure=args.insecure)
        if args.json:
            print_json(data)
            return 0
        instance = data.get("instance", {})
        say(_c("VPS " + str(instance.get("name") or uuid), "1;35"))
        detail(f"State:   {instance.get('state')}  ·  {instance.get('os')}  ·  {instance.get('image')}")
        detail(f"CPU/RAM: {instance.get('vcpu')} vCPU  ·  {instance.get('memory_mb')} MB  ·  {instance.get('disk_gb')} GB")
        detail(f"Access:  {data.get('node_host')}:{instance.get('ssh_port') or instance.get('rdp_port') or '-'}")
        detail(f"Autostart: {'on' if instance.get('autostart') else 'off'}  ·  backups: {instance.get('backup_count') or 0}")
        detail(f"Hostname: {instance.get('hostname') or '-'}")
        if instance.get("error"):
            warn(str(instance["error"]))
        return 0

    if action in ("stats", "status-live", "metrics"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        data = api_call(base, "GET", f"/vps/{urllib.parse.quote(uuid)}/stats", key,
                        insecure=args.insecure)
        if args.json:
            print_json(data)
            return 0
        say(_c("VPS live statistics", "1;35"))

        def _bytes(value: Any) -> str:
            try:
                size = float(value)
            except (TypeError, ValueError):
                return "-"
            if size < 0:
                return "-"
            for unit in ("B", "KB", "MB", "GB", "TB"):
                if size < 1024 or unit == "TB":
                    return f"{size:.0f} {unit}" if unit == "B" else f"{size:.1f} {unit}"
                size /= 1024
            return "-"

        def _percent(used: Any, total: Any) -> str:
            try:
                if not total or float(total) <= 0:
                    return "-"
                return f"{max(0.0, min(100.0, float(used) / float(total) * 100)):.0f}%"
            except (TypeError, ValueError):
                return "-"

        detail(f"Source:  {data.get('source', 'host')}"
               + ("" if data.get("available") else " (guest not reachable yet)"))
        cpu = data.get("cpu_percent")
        detail(f"CPU:     {'-' if cpu is None else str(round(float(cpu), 1)) + '%'}"
               f"  ·  load {data.get('load_1', '-'):} / {data.get('load_5', '-'):} / {data.get('load_15', '-'):}")
        detail(f"Memory:  {_percent(data.get('memory_used_bytes'), data.get('memory_total_bytes'))}"
               f"  ·  {_bytes(data.get('memory_used_bytes'))} / {_bytes(data.get('memory_total_bytes'))}")
        detail(f"Disk:    {_percent(data.get('disk_used_bytes'), data.get('disk_total_bytes'))}"
               f"  ·  {_bytes(data.get('disk_used_bytes'))} / {_bytes(data.get('disk_total_bytes'))}")
        detail(f"Network: {_bytes(data.get('network_rx_bps'))}/s in  ·  {_bytes(data.get('network_tx_bps'))}/s out")
        detail(f"Uptime:  {data.get('guest_uptime_seconds') or 0}s")
        if data.get("reason"):
            warn(str(data["reason"]))
        return 0

    if action in ("console", "exec", "run"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        command = (args.guest_command or "").strip()
        if not command:
            command = ask("Command", required=True)
        data = api_call(base, "POST", f"/vps/{urllib.parse.quote(uuid)}/console", key,
                        payload={"command": command}, insecure=args.insecure,
                        allow=(200, 201, 202))
        if args.json:
            print_json(data)
            return 0
        if data.get("output"):
            say(str(data["output"]).rstrip("\n"))
        code = data.get("exit_code")
        detail(f"exit {code if code is not None else '?'} · {data.get('duration_ms', '?')} ms")
        return 0

    if action in ("credentials", "creds"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        data = api_call(base, "GET", f"/vps/{urllib.parse.quote(uuid)}/credentials", key,
                        insecure=args.insecure)
        if args.json:
            print_json(data)
            return 0
        say(_c("VPS credentials", "1;35"))
        detail(f"User:     {data.get('username')}")
        detail(f"Password: {data.get('password')}")
        detail(f"SSH port: {data.get('ssh_port')}  ·  RDP port: {data.get('rdp_port')}")
        detail(f"VNC:      127.0.0.1:{data.get('vnc_port')}  ·  password: {data.get('vnc_password')}")
        return 0

    if action in ("autostart", "autostart-on", "autostart-off"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        choice = (args.autostart or "").strip().lower()
        if action == "autostart-on":
            enabled = True
        elif action == "autostart-off":
            enabled = False
        else:
            if choice in ("", "toggle"):
                current = api_call(base, "GET", f"/vps/{urllib.parse.quote(uuid)}", key,
                                   insecure=args.insecure).get("instance", {})
                enabled = not bool(current.get("autostart"))
            else:
                enabled = choice in ("on", "true", "1", "yes")
        data = api_call(base, "PATCH", f"/vps/{urllib.parse.quote(uuid)}", key,
                        payload={"autostart": enabled}, insecure=args.insecure)
        if args.json:
            print_json(data)
        else:
            ok("Autostart " + ("enabled" if enabled else "disabled"))
        return 0

    if action in ("backups", "backup-list"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        data = api_call(base, "GET", f"/vps/{urllib.parse.quote(uuid)}/backups", key,
                        insecure=args.insecure)
        if args.json:
            print_json(data)
            return 0
        backups = data.get("backups", [])
        say(_c("Backups", "1;35"))
        if not backups:
            say("No backups yet. Create one with: agent.py vps backup-create --uuid … --label nightly")
            return 0
        for item in backups:
            size = int(item.get("size_bytes") or 0) / 1024 / 1024
            say(f"  {item.get('id')}  {size:.0f} MB  {item.get('label') or 'manual backup'}")
        return 0

    if action in ("backup-create", "backup"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        label = (args.label or "").strip() or ask("Backup label", default="Manual backup")
        data = api_call(base, "POST", f"/vps/{urllib.parse.quote(uuid)}/backups", key,
                        payload={"label": label}, insecure=args.insecure, allow=(200, 202))
        if args.json:
            print_json(data)
        else:
            ok("Backup queued")
            detail("Operation: " + str(data.get("operation")))
        return 0

    if action in ("backup-restore",):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        backup = (args.backup_id or "").strip() or ask("Backup id", required=True)
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        if not args.yes and not ask_yes_no(f"Restore {backup}? The current disk will be replaced.", default=False):
            say("Aborted.")
            return 0
        data = api_call(base, "POST", f"/vps/{urllib.parse.quote(uuid)}/backups/{urllib.parse.quote(backup)}/restore",
                        key, insecure=args.insecure, allow=(200, 202))
        if args.json:
            print_json(data)
        else:
            ok("Restore queued")
            detail("Operation: " + str(data.get("operation")))
        return 0

    if action in ("backup-delete", "backup-rm"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        backup = (args.backup_id or "").strip() or ask("Backup id", required=True)
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        if not args.yes and not ask_yes_no(f"Delete backup {backup}?", default=False):
            say("Aborted.")
            return 0
        data = api_call(base, "DELETE", f"/vps/{urllib.parse.quote(uuid)}/backups/{urllib.parse.quote(backup)}",
                        key, insecure=args.insecure)
        if args.json:
            print_json(data)
        else:
            ok("Backup deleted")
        return 0

    if action in ("files", "ls-files", "file-list"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        path = (args.path or "/home/venom").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        quoted = urllib.parse.urlencode({"path": path})
        data = api_call(base, "GET", f"/vps/{urllib.parse.quote(uuid)}/files?{quoted}", key,
                        insecure=args.insecure)
        if args.json:
            print_json(data)
            return 0
        say(_c("Files in " + str(data.get("path")), "1;35"))
        parent = data.get("path")
        if parent not in (None, "/"):
            detail("..")
        for item in data.get("entries", []):
            kind = "dir " if item.get("type") == "dir" else "file"
            size = "" if item.get("type") == "dir" else f"{int(item.get('size') or 0):>10}"
            say(f"  {kind}  {size}  {item.get('name')}")
        return 0

    if action in ("upload", "upload-file"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        local = (args.file or "").strip() or ask("Local file path", required=True)
        source = Path(local).expanduser()
        if not source.is_file():
            die(f"{source} is not a file.")
        boundary = "----venom" + secrets.token_hex(16)
        name = source.name.replace('"', "_").replace("\r", "_").replace("\n", "_")
        body = b"".join([
            f"--{boundary}\r\nContent-Disposition: form-data; name=\"path\"\r\n\r\n{args.path or '/home/venom'}\r\n".encode(),
            f"--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{name}\"\r\n"
            "Content-Type: application/octet-stream\r\n\r\n".encode(),
            source.read_bytes(),
            b"\r\n",
            f"--{boundary}--\r\n".encode(),
        ])
        url = base.rstrip("/") + f"/vps/{urllib.parse.quote(uuid)}/files"
        code, raw = api_send_raw("POST", url, key, body, f"multipart/form-data; boundary={boundary}",
                                 insecure=args.insecure)
        if code not in (200, 201, 202):
            raise RuntimeError("Upload failed: " + raw.decode("utf-8", "replace")[:800])
        if args.json:
            say(raw.decode("utf-8", "replace"))
        else:
            ok(f"Uploaded {name}")
        return 0

    if action in ("download", "download-file"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        path = (args.path or "").strip()
        if not uuid or not path:
            die("Pass --uuid and --path.")
        quoted = urllib.parse.urlencode({"path": path})
        data = api_download(base.rstrip("/") + f"/vps/{urllib.parse.quote(uuid)}/files/download?{quoted}",
                            key, insecure=args.insecure)
        target = Path((args.output or Path(path).name).strip()).expanduser()
        target.write_bytes(data)
        ok(f"Saved {len(data)} bytes to {target}")
        return 0

    if action in ("mkdir", "make-dir"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        name = (args.name or "").strip() or ask("Folder name", required=True)
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        data = api_call(base, "POST", f"/vps/{urllib.parse.quote(uuid)}/files/mkdir", key,
                        payload={"path": args.path or "/home/venom", "name": name}, insecure=args.insecure)
        if args.json:
            print_json(data)
        else:
            ok("Created " + str(data.get("path")))
        return 0

    if action in ("rename-file", "file-rename"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        name = (args.name or "").strip() or ask("New name", required=True)
        if not uuid or not args.path:
            die("Pass --uuid and --path.")
        data = api_call(base, "POST", f"/vps/{urllib.parse.quote(uuid)}/files/rename", key,
                        payload={"path": args.path, "name": name}, insecure=args.insecure)
        if args.json:
            print_json(data)
        else:
            ok("Renamed to " + str(data.get("path")))
        return 0

    if action in ("delete-file", "file-delete", "rm"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid or not args.path:
            die("Pass --uuid and --path.")
        if not args.yes and not ask_yes_no(f"Delete {args.path}?", default=False):
            say("Aborted.")
            return 0
        data = api_call(base, "DELETE", f"/vps/{urllib.parse.quote(uuid)}/files", key,
                        payload={"path": args.path}, insecure=args.insecure)
        if args.json:
            print_json(data)
        else:
            ok("Deleted " + str(data.get("path")))
        return 0

    if action in ("start", "stop", "reboot", "reinstall", "destroy", "action"):
        uuid = (args.vps_uuid or args.uuid or "").strip()
        if not uuid:
            die("Pass the VPS uuid with --uuid.")
        command = (args.vps_command or action).lower()
        if command not in ("start", "stop", "reboot", "reinstall", "destroy"):
            die("Action must be start, stop, reboot, reinstall or destroy.")
        if command in ("destroy", "reinstall") and not args.yes:
            if not ask_yes_no(f"{command.title()} {uuid}? This can wipe the disk.", default=False):
                say("Aborted.")
                return 0
        payload: Dict[str, Any] = {}
        if command == "reinstall" and args.image:
            payload["image"] = args.image.strip()
        data = api_call(base, "POST", f"/vps/{urllib.parse.quote(uuid)}/{command}", key,
                        insecure=args.insecure, payload=payload or None, allow=(200, 202))
        if args.json:
            print_json(data)
        else:
            ok(f"{command.title()} queued")
            detail(f"Operation: {data.get('operation')}")
        return 0

    die(f"Unknown VPS action: {action}")


def command_servers(args: argparse.Namespace) -> int:
    panel_url, key = resolve_panel(args, "any")
    action = (args.server_action or "list").lower()
    client_mode = key.startswith("ptlc_")
    base = panel_url + ("/api/client" if client_mode else "/api/application")

    if action in ("list", "ls"):
        if client_mode:
            data = api_call(base, "GET", "/", key, insecure=args.insecure)
        else:
            data = api_call(base, "GET", "/servers", key, insecure=args.insecure)
        if args.json:
            print_json(data)
            return 0
        items = data.get("data", []) if isinstance(data, dict) else []
        say(_c("Game servers", "1;35"))
        if not items:
            say("No servers found for this key.")
            return 0
        for item in items:
            attrs = item.get("attributes", item)
            ident = attrs.get("identifier") or attrs.get("uuid") or attrs.get("id")
            say(f"  {attrs.get('name', '?')}  [{ident}]  node={attrs.get('node', '-')}")
            detail(f"memory {attrs.get('limits', {}).get('memory', attrs.get('memory', '?'))} MB · "
                   f"disk {attrs.get('limits', {}).get('disk', attrs.get('disk', '?'))} MB")
        return 0

    if action in ("power", "start", "stop", "restart", "kill"):
        server = (args.server or "").strip()
        if not server:
            die("Pass the server id/uuid with --server.")
        signal = action if action != "power" else (args.signal or "start")
        if signal == "reboot":
            signal = "restart"
        if signal not in ("start", "stop", "restart", "kill"):
            die("Signal must be start, stop, restart or kill.")
        if client_mode:
            api_call(base, "POST", f"/servers/{urllib.parse.quote(server)}/power", key,
                     payload={"signal": signal}, insecure=args.insecure, allow=(200, 202, 204))
        else:
            api_call(base, "POST", f"/servers/{urllib.parse.quote(server)}/power", key,
                     payload={"signal": signal}, insecure=args.insecure, allow=(200, 202, 204))
        ok(f"Sent {signal} to server {server}")
        return 0

    die(f"Unknown server action: {action}")


def command_users(args: argparse.Namespace) -> int:
    panel_url, key = resolve_panel(args, "application")
    data = api_call(panel_url + "/api/application", "GET", "/users", key, insecure=args.insecure)
    if args.json:
        print_json(data)
        return 0
    say(_c("Panel users", "1;35"))
    for item in data.get("data", []):
        attrs = item.get("attributes", item)
        detail(f"#{attrs.get('id')}  {attrs.get('username')}  {attrs.get('email')}  "
               f"{'admin' if attrs.get('root_admin') else 'client'}")
    return 0


def command_nodes(args: argparse.Namespace) -> int:
    panel_url, key = resolve_panel(args, "application")
    data = api_call(panel_url + "/api/application", "GET", "/nodes", key, insecure=args.insecure)
    if args.json:
        print_json(data)
        return 0
    say(_c("Panel nodes", "1;35"))
    for item in data.get("data", []):
        attrs = item.get("attributes", item)
        detail(f"#{attrs.get('id')}  {attrs.get('name')}  {attrs.get('scheme', 'http')}://"
               f"{attrs.get('fqdn')}:{attrs.get('daemon_listen', attrs.get('daemon_port', 8080))}  "
               f"{'maintenance' if attrs.get('maintenance_mode') else 'online'}")
    return 0


def command_ssl(args: argparse.Namespace) -> int:
    require_root(args)
    target = (args.domain or "").strip() or ask(
        "Domain or IP for the certificate", default=detect_public_ip() or "localhost"
    )
    cert_dir = Path("/etc/venom-agent/ssl")
    cert_dir.mkdir(parents=True, exist_ok=True)
    key_file = cert_dir / "privkey.pem"
    cert_file = cert_dir / "fullchain.pem"

    if args.letsencrypt:
        if is_ip(target) or target == "localhost":
            die("Let's Encrypt needs a public DNS name, not an IP. Use --self-signed instead.")
        email = (args.email or "").strip() or ask("Email for Let's Encrypt expiry notices", required=True)
        if not have("certbot"):
            step("Installing certbot")
            install_packages()
            run(["apt-get", "install", "-y", "certbot", "python3-certbot-nginx"])
        run(["certbot", "certonly", "--nginx", "-d", target, "--email", email,
             "--agree-tos", "--non-interactive"])
        ok(f"Certificate issued for {target}")
        detail(f"cert: /etc/letsencrypt/live/{target}/fullchain.pem")
        detail(f"key:  /etc/letsencrypt/live/{target}/privkey.pem")
        detail("Reload your web server: nginx -t && systemctl reload nginx")
        return 0

    san = f"IP:{target}" if is_ip(target) else f"DNS:{target}"
    run([
        "openssl", "req", "-x509", "-nodes", "-newkey", "rsa:2048", "-days", "825",
        "-keyout", str(key_file), "-out", str(cert_file),
        "-subj", f"/CN={target}", "-addext", f"subjectAltName={san},DNS:localhost,IP:127.0.0.1",
    ])
    os.chmod(key_file, 0o600)
    os.chmod(cert_file, 0o644)
    snippet = cert_dir / "nginx-ssl.conf"
    write_file(snippet, (
        "server {\n"
        "    listen 443 ssl;\n"
        "    listen [::]:443 ssl;\n"
        f"    server_name {target} localhost;\n\n"
        f"    ssl_certificate     {cert_file};\n"
        f"    ssl_certificate_key {key_file};\n"
        "    ssl_protocols TLSv1.2 TLSv1.3;\n\n"
        "    # Add your usual root/location blocks here.\n"
        "}\n"
    ), 0o644)
    ok(f"Self-signed certificate created for {target}")
    detail(f"cert:    {cert_file}")
    detail(f"key:     {key_file} (0600)")
    detail(f"nginx:   {snippet}")
    say("Include the snippet in your nginx site, then: nginx -t && systemctl reload nginx")
    say("For a trusted certificate use: agent.py ssl --letsencrypt --domain panel.example.com")
    return 0


def interactive_menu(args: argparse.Namespace) -> int:
    print_banner()
    print_panel_state()

    options = [
        ("Install / register this node", "install"),
        ("Node status and health", "status"),
        ("Deploy a new VPS", "vps-create"),
        ("List and manage VPS", "vps"),
        ("List game servers", "servers"),
        ("Install / repair the VPS helper", "vps-helper"),
        ("Create an SSL certificate", "ssl"),
        ("Update Wings", "update"),
        ("Restart Wings", "restart"),
        ("Show logs", "logs"),
        ("Show help", "help"),
        ("Uninstall the agent", "uninstall"),
    ]
    for index, (label, _) in enumerate(options, start=1):
        say(f"    {_c(str(index).rjust(2), '35')}  {label}")
    say()

    choice = ask_choice("Choose an option", [label for label, _ in options], default=1, show=False)
    action = options[choice - 1][1]

    handlers = {
        "install": lambda: command_install(args),
        "status": lambda: command_status(args),
        "vps-create": lambda: (setattr(args, "vps_action", "create"), command_vps(args))[1],
        "vps": lambda: (setattr(args, "vps_action", "list"), command_vps(args))[1],
        "servers": lambda: (setattr(args, "server_action", "list"), command_servers(args))[1],
        "vps-helper": lambda: command_vps_helper(args),
        "ssl": lambda: command_ssl(args),
        "update": lambda: command_update(args),
        "restart": lambda: command_restart(args),
        "logs": lambda: command_logs(args),
        "help": lambda: (build_parser().print_help(), 0)[1],
        "uninstall": lambda: command_uninstall(args),
    }

    return int(handlers[action]() or 0)


# ---------------------------------------------------------------------------
# CLI
# ---------------------------------------------------------------------------
def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="agent.py",
        description="Install and maintain a Venom/Pterodactyl Wings node on this machine.",
        epilog="Run without arguments for the interactive wizard.",
    )
    parser.add_argument("command", nargs="?", default="install",
                        choices=["install", "status", "update", "restart", "logs", "config", "uninstall",
                                 "vps", "vps-helper", "servers", "users", "nodes", "ssl", "menu"])
    parser.add_argument("--panel-url", help="Panel URL, e.g. https://panel.example.com")
    parser.add_argument("--api-key", help="Panel API key (ptla_… application, or ptlc_… client for VPS)")
    parser.add_argument("--client-key", help="Client API key (ptlc_…) for VPS commands")
    parser.add_argument("--json", action="store_true", help="Print raw JSON for panel commands")
    parser.add_argument("--node-id", type=int, help="Existing panel node id")
    parser.add_argument("--create-node", action="store_true", help="Create the node in the panel")
    parser.add_argument("--location-id", type=int, help="Location id for --create-node")
    parser.add_argument("--node-name", help="Name for a newly created node")
    parser.add_argument("--fqdn", help="Public IP/hostname the panel should connect to")
    parser.add_argument("--allocations", help=f"Port ranges, default {DEFAULT_ALLOCATIONS}")
    parser.add_argument("--node-uuid", help="Manual mode: node UUID")
    parser.add_argument("--token-id", help="Manual mode: token id")
    parser.add_argument("--token", help="Manual mode: token (prefer the interactive prompt)")
    parser.add_argument("--config-file", help="Use an existing config.yml")
    parser.add_argument("--daemon-port", type=int, help=f"Wings API port (default {DEFAULT_DAEMON_PORT})")
    parser.add_argument("--sftp-port", type=int, help=f"SFTP port (default {DEFAULT_SFTP_PORT})")
    parser.add_argument("--wings-version", help="Wings release tag, e.g. v1.11.13 (default: latest)")
    parser.add_argument("--skip-docker", action="store_true", help="Do not install Docker")
    parser.add_argument("--no-vps", action="store_true", help="Do not install the QEMU/VPS helper (installed by default)")
    parser.add_argument("--allow-no-docker", action="store_true", help="Continue if Docker is unavailable")
    parser.add_argument("--open-game-ports", action="store_true", help="Open the first game port range in ufw/firewalld")
    parser.add_argument("--insecure", action="store_true", help="Skip TLS verification for the panel API")
    parser.add_argument("--dry-run", action="store_true", help="Show the plan without changing anything")
    parser.add_argument("--force", action="store_true", help="Overwrite config without asking")
    parser.add_argument("--purge", action="store_true", help="uninstall: also delete config and state")
    parser.add_argument("--lines", type=int, default=200, help="logs: number of lines")
    parser.add_argument("--follow", action="store_true", help="logs: follow output")
    parser.add_argument("--yes", action="store_true", help="Assume yes for confirmations")

    # Panel commands
    parser.add_argument("--vps-action", help="vps: list, show, create, rename, status, stats, console, credentials, "
                                             "autostart, backups, backups-create/restore/delete, files, upload, "
                                             "download, mkdir, rename-file, delete-file or a power action")
    parser.add_argument("--vps-uuid", help="vps: target instance uuid")
    parser.add_argument("--uuid", help="vps: target instance uuid (alias)")
    parser.add_argument("--vps-command", help="vps: start|stop|reboot|reinstall|destroy")
    parser.add_argument("--command", dest="guest_command", help="vps console: command to run in the guest")
    parser.add_argument("--operation", help="vps: operation id to poll")
    parser.add_argument("--name", help="vps: machine name / new file or folder name")
    parser.add_argument("--plan", help="vps create: plan key (see vps list)")
    parser.add_argument("--image", help="vps create/reinstall: image key (see vps list)")
    parser.add_argument("--hostname", help="vps create: guest hostname")
    parser.add_argument("--ssh-key", help="vps create: SSH public key text")
    parser.add_argument("--ssh-key-file", help="vps create: read the SSH public key from a file")
    parser.add_argument("--password", help="vps create: guest password (optional)")
    parser.add_argument("--path", help="vps files: remote path")
    parser.add_argument("--file", help="vps upload: local file path")
    parser.add_argument("--output", help="vps download: local destination path")
    parser.add_argument("--label", help="vps backup-create: backup label")
    parser.add_argument("--backup-id", help="vps backup-restore/delete: backup id")
    parser.add_argument("--autostart", help="vps autostart: on|off|toggle")
    parser.add_argument("--server", help="servers: server id or uuid")
    parser.add_argument("--signal", help="servers power: start|stop|restart|kill")
    parser.add_argument("--server-action", help="servers: list or power")
    parser.add_argument("--domain", help="ssl: domain or IP for the certificate")
    parser.add_argument("--email", help="ssl --letsencrypt: account email")
    parser.add_argument("--letsencrypt", action="store_true", help="ssl: use certbot instead of self-signed")
    parser.add_argument("--self-signed", action="store_true", help="ssl: force a self-signed certificate")
    return parser


def main(argv: Optional[List[str]] = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)

    if args.daemon_port is not None and not (1 <= args.daemon_port <= 65535):
        parser.error("--daemon-port must be 1-65535")
    if args.sftp_port is not None and not (1 <= args.sftp_port <= 65535):
        parser.error("--sftp-port must be 1-65535")

    commands = {
        "install": command_install,
        "status": command_status,
        "update": command_update,
        "restart": command_restart,
        "logs": command_logs,
        "config": command_config,
        "uninstall": command_uninstall,
        "vps": command_vps,
        "vps-helper": command_vps_helper,
        "servers": command_servers,
        "users": command_users,
        "nodes": command_nodes,
        "ssl": command_ssl,
        "menu": interactive_menu,
    }
    try:
        if not argv and sys.stdin.isatty():
            return interactive_menu(args)
        return commands[args.command](args)
    except RuntimeError as exc:
        fail(str(exc))
        log(str(exc), "ERROR")
        return 1
    except KeyboardInterrupt:
        say("")
        warn("Cancelled.")
        return 130


if __name__ == "__main__":
    # Pass the real CLI arguments through: argument-less interactive mode must
    # only trigger when the user actually ran `agent.py` with no command.
    sys.exit(main(sys.argv[1:]))
