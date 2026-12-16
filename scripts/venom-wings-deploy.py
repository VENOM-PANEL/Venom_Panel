#!/usr/bin/env python3
"""Venom Wings deploy helper.

This is the *privileged* half of the one-click node deployment feature.

The web process (``www-data``) never runs anything as root. It only writes a
small request JSON file into ``/var/lib/venom/deploy/requests``. This helper
runs as root (via ``venom-wings-deploy.service``), validates the request, and
performs the actual install:

  1. install Docker (if missing) and enable it
  2. download the Wings binary for this CPU architecture
  3. write ``/etc/pterodactyl/config.yml`` from the supplied node config
  4. write and enable the ``wings`` systemd unit
  5. start Wings and report the live result

Every request gets a status JSON + log file under
``/var/lib/venom/deploy/status`` that the panel polls. Requests are moved to
``processed/`` before execution so a request is handled exactly once.

Safety notes:
  * no shell=True anywhere; commands are executed as argument lists
  * all request fields are validated before use
  * config.yml is written to a fixed path with mode 0600
  * malformed requests are rejected and reported, never executed
"""

from __future__ import annotations

import argparse
import json
import os
import re
import shutil
import signal
import stat
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any

# ---------------------------------------------------------------------------
# Configuration (env overrides make local testing possible)
# ---------------------------------------------------------------------------
ROOT = Path(os.environ.get("VENOM_DEPLOY_ROOT", "/var/lib/venom/deploy"))
REQUESTS = ROOT / "requests"
PROCESSED = ROOT / "processed"
STATUS = ROOT / "status"
GLOBAL_LOG = Path(os.environ.get("VENOM_DEPLOY_LOG", "/var/log/venom-wings-deploy.log"))

WINGS_CONFIG = Path(os.environ.get("VENOM_WINGS_CONFIG", "/etc/pterodactyl/config.yml"))
WINGS_BIN = Path(os.environ.get("VENOM_WINGS_BIN", "/usr/local/bin/wings"))
WINGS_UNIT = Path(os.environ.get("VENOM_WINGS_UNIT", "/etc/systemd/system/wings.service"))
WINGS_DATA = Path(os.environ.get("VENOM_WINGS_DATA", "/var/lib/pterodactyl/volumes"))

WINGS_RELEASE = os.environ.get(
    "VENOM_WINGS_RELEASE_URL",
    "https://github.com/pterodactyl/wings/releases/latest/download",
)

POLL_INTERVAL = float(os.environ.get("VENOM_DEPLOY_POLL", "2"))
MAX_CONFIG_BYTES = 64 * 1024

REQUEST_ID_RE = re.compile(r"^[A-Za-z0-9_-]{8,64}$")
PANEL_URL_RE = re.compile(r"^https?://[A-Za-z0-9._:\-\[\]]+(/[A-Za-z0-9._~%/\-]*)?$")
FQDN_RE = re.compile(r"^[A-Za-z0-9._:\-\[\]]{1,255}$")
ABS_PATH_RE = re.compile(r"^/[A-Za-z0-9._\-/]{0,255}$")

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
# Logging / status helpers
# ---------------------------------------------------------------------------
def _stamp() -> str:
    return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())


def ensure_dirs() -> None:
    for directory in (ROOT, REQUESTS, PROCESSED, STATUS):
        directory.mkdir(parents=True, exist_ok=True)


def log(message: str, request_id: str | None = None) -> None:
    line = f"[{_stamp()}] {message}"
    try:
        GLOBAL_LOG.parent.mkdir(parents=True, exist_ok=True)
        with GLOBAL_LOG.open("a", encoding="utf-8") as handle:
            handle.write(line + "\n")
    except OSError:
        pass

    if request_id:
        append_request_log(request_id, line)

    print(line, file=sys.stderr, flush=True)


def request_log_path(request_id: str) -> Path:
    return STATUS / f"{request_id}.log"


def append_request_log(request_id: str, line: str) -> None:
    try:
        with request_log_path(request_id).open("a", encoding="utf-8") as handle:
            handle.write(line + "\n")
        os.chmod(request_log_path(request_id), 0o640)
    except OSError:
        pass


def write_json_atomic(path: Path, payload: dict[str, Any], mode: int = 0o644) -> None:
    """Write JSON via a temp file in the same directory, then rename."""
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix=f".{path.name}.", dir=str(path.parent))
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            json.dump(payload, handle, indent=2, sort_keys=True)
            handle.write("\n")
        os.chmod(tmp, mode)
        os.replace(tmp, path)
    finally:
        if os.path.exists(tmp):
            os.unlink(tmp)


def write_status(request_id: str, payload: dict[str, Any]) -> None:
    data = {
        "request_id": request_id,
        "updated_at": _stamp(),
        **payload,
    }
    write_json_atomic(STATUS / f"{request_id}.json", data, 0o640)


def read_status(request_id: str) -> dict[str, Any] | None:
    path = STATUS / f"{request_id}.json"
    try:
        with path.open("r", encoding="utf-8") as handle:
            return json.load(handle)
    except (OSError, ValueError):
        return None


# ---------------------------------------------------------------------------
# Command runner
# ---------------------------------------------------------------------------
def run(cmd: list[str], request_id: str, timeout: int = 600) -> tuple[int, str]:
    log("+ " + " ".join(cmd), request_id)
    try:
        proc = subprocess.run(
            cmd,
            capture_output=True,
            text=True,
            timeout=timeout,
            check=False,
        )
    except FileNotFoundError:
        return 127, f"command not found: {cmd[0]}"
    except subprocess.TimeoutExpired:
        return 124, f"command timed out after {timeout}s: {' '.join(cmd)}"

    output = (proc.stdout or "") + (proc.stderr or "")
    if output.strip():
        for line in output.rstrip().splitlines()[-40:]:
            append_request_log(request_id, "  " + line)
    return proc.returncode, output


# ---------------------------------------------------------------------------
# Validation
# ---------------------------------------------------------------------------
class RequestError(Exception):
    pass


def _require_str(data: dict[str, Any], key: str, pattern: re.Pattern[str], label: str) -> str:
    value = data.get(key)
    if not isinstance(value, str) or not pattern.match(value):
        raise RequestError(f"invalid {label}")
    return value


def _require_port(data: dict[str, Any], key: str) -> int:
    value = data.get(key)
    if isinstance(value, bool) or not isinstance(value, int) or not (1 <= value <= 65535):
        raise RequestError(f"invalid {key}")
    return value


def validate_request(raw: Any) -> dict[str, Any]:
    if not isinstance(raw, dict):
        raise RequestError("request body must be a JSON object")

    request_id = _require_str(raw, "request_id", REQUEST_ID_RE, "request_id")
    node_id = raw.get("node_id")
    if isinstance(node_id, bool) or not isinstance(node_id, int) or not (1 <= node_id <= 2_147_483_647):
        raise RequestError("invalid node_id")

    panel_url = _require_str(raw, "panel_url", PANEL_URL_RE, "panel_url")
    if len(panel_url) > 512:
        raise RequestError("panel_url too long")

    fqdn = _require_str(raw, "fqdn", FQDN_RE, "fqdn")
    daemon_port = _require_port(raw, "daemon_port")
    sftp_port = _require_port(raw, "sftp_port")

    data_dir = _require_str(raw, "data_dir", ABS_PATH_RE, "data_dir")
    if "/../" in data_dir or data_dir.endswith("/.."):
        raise RequestError("invalid data_dir")

    scheme = raw.get("scheme")
    if scheme not in ("http", "https"):
        raise RequestError("invalid scheme")

    config_yaml = raw.get("config_yaml")
    if not isinstance(config_yaml, str) or not config_yaml.strip():
        raise RequestError("config_yaml missing")
    if len(config_yaml.encode("utf-8")) > MAX_CONFIG_BYTES:
        raise RequestError("config_yaml too large")
    if "\x00" in config_yaml:
        raise RequestError("config_yaml contains a null byte")
    for required in ("uuid:", "token_id:", "token:", "remote:"):
        if required not in config_yaml:
            raise RequestError(f"config_yaml missing required key: {required}")

    return {
        "request_id": request_id,
        "node_id": node_id,
        "node_name": str(raw.get("node_name") or f"node-{node_id}")[:128],
        "panel_url": panel_url.rstrip("/"),
        "fqdn": fqdn,
        "daemon_port": daemon_port,
        "sftp_port": sftp_port,
        "scheme": scheme,
        "behind_proxy": bool(raw.get("behind_proxy", False)),
        "ssl": bool(raw.get("ssl", False)),
        "data_dir": data_dir,
        "config_yaml": config_yaml,
        "install_docker": bool(raw.get("install_docker", True)),
        "force": bool(raw.get("force", False)),
        "requested_by": str(raw.get("requested_by") or "system")[:128],
    }


# ---------------------------------------------------------------------------
# Installation steps
# ---------------------------------------------------------------------------
def detect_arch() -> str:
    machine = os.uname().machine.lower()
    if machine in ("x86_64", "amd64"):
        return "amd64"
    if machine in ("aarch64", "arm64"):
        return "arm64"
    raise RequestError(f"unsupported CPU architecture: {machine}")


def docker_available() -> bool:
    return shutil.which("docker") is not None


def install_docker(req: dict[str, Any]) -> None:
    if docker_available():
        log("Docker is already installed", req["request_id"])
        return

    rc, _ = run(["apt-get", "update", "-y"], req["request_id"], timeout=900)
    if rc != 0:
        raise RequestError("apt-get update failed (see log)")

    rc, out = run(
        ["apt-get", "install", "-y", "--no-install-recommends", "docker.io"],
        req["request_id"],
        timeout=1800,
    )
    if rc != 0:
        raise RequestError(f"failed to install Docker: {out.strip()[-400:]}")
    if not docker_available():
        raise RequestError("Docker install finished but the docker binary is missing")


def enable_docker(req: dict[str, Any]) -> None:
    run(["systemctl", "enable", "--now", "docker"], req["request_id"], timeout=120)


def download_wings(req: dict[str, Any]) -> None:
    if WINGS_BIN.exists() and not req["force"]:
        rc, out = run([str(WINGS_BIN), "version"], req["request_id"], timeout=30)
        if rc == 0:
            log("Wings already installed: " + (out.strip().splitlines()[-1] if out.strip() else "ok"), req["request_id"])
            return

    arch = detect_arch()
    url = f"{WINGS_RELEASE}/wings_linux_{arch}"
    log(f"Downloading Wings from {url}", req["request_id"])

    WINGS_BIN.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix=".wings.", dir=str(WINGS_BIN.parent))
    try:
        request = urllib.request.Request(url, headers={"User-Agent": "venom-panel-deploy/1.0"})
        with urllib.request.urlopen(request, timeout=180) as response, os.fdopen(fd, "wb") as handle:
            shutil.copyfileobj(response, handle)
        os.chmod(tmp, 0o755)
        os.replace(tmp, WINGS_BIN)
    except urllib.error.URLError as exc:
        raise RequestError(f"download failed: {exc}") from exc
    finally:
        if os.path.exists(tmp):
            os.unlink(tmp)

    rc, out = run([str(WINGS_BIN), "version"], req["request_id"], timeout=30)
    if rc != 0:
        raise RequestError("downloaded Wings binary does not run (see log)")
    log("Installed Wings: " + (out.strip().splitlines()[-1] if out.strip() else "ok"), req["request_id"])


def write_config(req: dict[str, Any]) -> None:
    WINGS_CONFIG.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix=".config.", dir=str(WINGS_CONFIG.parent))
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            handle.write(req["config_yaml"])
            if not req["config_yaml"].endswith("\n"):
                handle.write("\n")
        os.chmod(tmp, 0o600)
        os.replace(tmp, WINGS_CONFIG)
    finally:
        if os.path.exists(tmp):
            os.unlink(tmp)

    WINGS_DATA.mkdir(parents=True, exist_ok=True)
    log(f"Wrote {WINGS_CONFIG}", req["request_id"])


def write_unit(req: dict[str, Any]) -> None:
    WINGS_UNIT.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix=".wings-unit.", dir=str(WINGS_UNIT.parent))
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            handle.write(UNIT_TEMPLATE)
        os.chmod(tmp, 0o644)
        os.replace(tmp, WINGS_UNIT)
    finally:
        if os.path.exists(tmp):
            os.unlink(tmp)

    run(["systemctl", "daemon-reload"], req["request_id"], timeout=60)
    log(f"Wrote {WINGS_UNIT}", req["request_id"])


def wings_active() -> bool:
    try:
        proc = subprocess.run(
            ["systemctl", "is-active", "--quiet", "wings"],
            capture_output=True,
            timeout=20,
            check=False,
        )
        return proc.returncode == 0
    except (OSError, subprocess.SubprocessError):
        return False


def wings_journal(lines: int = 60) -> str:
    try:
        proc = subprocess.run(
            ["journalctl", "-u", "wings", "-n", str(lines), "--no-pager"],
            capture_output=True,
            text=True,
            timeout=30,
            check=False,
        )
        return (proc.stdout or "") + (proc.stderr or "")
    except (OSError, subprocess.SubprocessError):
        return ""


def start_wings(req: dict[str, Any]) -> None:
    run(["systemctl", "enable", "wings"], req["request_id"], timeout=60)
    rc, out = run(["systemctl", "restart", "wings"], req["request_id"], timeout=120)
    if rc != 0:
        raise RequestError("failed to start the wings service")

    deadline = time.time() + 30
    while time.time() < deadline:
        if wings_active():
            log("Wings is active", req["request_id"])
            return
        time.sleep(2)

    journal = wings_journal()
    for line in journal.splitlines()[-30:]:
        append_request_log(req["request_id"], "  journal: " + line)

    hint = ""
    if "docker" in journal.lower() and "connect" in journal.lower():
        hint = " (Wings could not reach the Docker daemon; verify Docker is running)"
    raise RequestError("wings did not become active" + hint)


def process_request(raw: dict[str, Any], move_from: Path | None = None) -> None:
    request_id = "unknown"
    try:
        req = validate_request(raw)
        request_id = req["request_id"]
    except RequestError as exc:
        # We may still know the request id well enough to report against it.
        candidate = raw.get("request_id") if isinstance(raw, dict) else None
        if isinstance(candidate, str) and REQUEST_ID_RE.match(candidate):
            request_id = candidate
        log(f"Rejected request: {exc}", request_id)
        write_status(
            request_id,
            {
                "state": "failed",
                "step": "validate",
                "message": f"Request rejected: {exc}",
                "node_id": raw.get("node_id") if isinstance(raw, dict) else None,
            },
        )
        return

    request_id = req["request_id"]
    started = _stamp()
    state: dict[str, Any] = {
        "state": "running",
        "step": "starting",
        "message": "Preparing deployment",
        "node_id": req["node_id"],
        "node_name": req["node_name"],
        "started_at": started,
    }
    write_status(request_id, state)
    log(f"Deploying Wings for node {req['node_id']} ({req['node_name']})", request_id)

    steps = [
        ("docker", "Installing Docker", install_docker),
        ("docker", "Enabling Docker", enable_docker),
        ("wings", "Downloading Wings", download_wings),
        ("config", "Writing Wings configuration", write_config),
        ("unit", "Installing systemd unit", write_unit),
        ("start", "Starting Wings", start_wings),
    ]

    try:
        for step, message, action in steps:
            state.update({"step": step, "message": message})
            write_status(request_id, state)
            action(req)

        state.update(
            {
                "state": "success",
                "step": "done",
                "message": "Wings installed and running",
                "finished_at": _stamp(),
            }
        )
        write_status(request_id, state)
        log("Deployment finished successfully", request_id)
    except (RequestError, Exception) as exc:  # noqa: BLE001 - report every failure
        message = str(exc) or exc.__class__.__name__
        log(f"Deployment failed: {message}", request_id)
        state.update(
            {
                "state": "failed",
                "step": state.get("step", "unknown"),
                "message": message,
                "finished_at": _stamp(),
            }
        )
        write_status(request_id, state)
    finally:
        if move_from is not None:
            try:
                append_request_log(request_id, f"--- request file: {move_from.name} ---")
            except OSError:
                pass


# ---------------------------------------------------------------------------
# Queue handling
# ---------------------------------------------------------------------------
def sorted_requests() -> list[Path]:
    try:
        files = [p for p in REQUESTS.iterdir() if p.is_file() and p.suffix == ".json"]
    except OSError:
        return []
    return sorted(files, key=lambda p: p.stat().st_mtime)


def claim(request_file: Path) -> Path | None:
    """Atomically move a request into processed/. Returns the new path or None."""
    target = PROCESSED / request_file.name
    try:
        os.replace(request_file, target)
    except OSError:
        return None
    return target


def handle_file(request_file: Path) -> None:
    claimed = claim(request_file)
    if claimed is None:
        return
    try:
        with claimed.open("r", encoding="utf-8") as handle:
            raw = json.load(handle)
    except (OSError, ValueError) as exc:
        log(f"Could not read request {claimed.name}: {exc}")
        return
    process_request(raw, move_from=claimed)


def process_once() -> int:
    ensure_dirs()
    count = 0
    for request_file in sorted_requests():
        handle_file(request_file)
        count += 1
    return count


def watch() -> int:
    ensure_dirs()
    log("venom-wings-deploy watcher started")
    stop = {"flag": False}

    def _stop(signum: int, _frame: Any) -> None:
        stop["flag"] = True

    signal.signal(signal.SIGTERM, _stop)
    signal.signal(signal.SIGINT, _stop)

    while not stop["flag"]:
        try:
            if process_once() == 0:
                time.sleep(POLL_INTERVAL)
        except Exception as exc:  # noqa: BLE001 - never let the watcher die
            log(f"Watcher error: {exc}")
            time.sleep(max(POLL_INTERVAL, 2))

    log("venom-wings-deploy watcher stopped")
    return 0


# ---------------------------------------------------------------------------
# CLI
# ---------------------------------------------------------------------------
def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Venom Wings deploy helper")
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument("--watch", action="store_true", help="run forever, processing queued requests")
    group.add_argument("--once", action="store_true", help="process queued requests once and exit")
    group.add_argument("--run", metavar="FILE", help="process a single request JSON file")
    group.add_argument("--status", metavar="REQUEST_ID", help="print the status JSON for a request")
    group.add_argument("--version", action="store_true", help="print helper version")
    args = parser.parse_args(argv)

    if args.version:
        print("venom-wings-deploy 1.0.0")
        return 0

    if args.status:
        data = read_status(args.status)
        if data is None:
            print("not found", file=sys.stderr)
            return 1
        print(json.dumps(data, indent=2, sort_keys=True))
        return 0

    if args.watch:
        return watch()

    if args.once:
        count = process_once()
        print(f"processed {count} request(s)")
        return 0

    if args.run:
        ensure_dirs()
        path = Path(args.run)
        try:
            with path.open("r", encoding="utf-8") as handle:
                raw = json.load(handle)
        except (OSError, ValueError) as exc:
            print(f"cannot read {path}: {exc}", file=sys.stderr)
            return 1
        process_request(raw)
        return 0

    parser.error("no action selected")
    return 2


if __name__ == "__main__":
    sys.exit(main())
