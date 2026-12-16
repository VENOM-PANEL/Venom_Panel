#!/usr/bin/env python3
"""Venom routing helper.

Runs as an unprivileged systemd service and turns small JSON requests written
by the panel into public TCP tunnels with Bore (https://github.com/ekzhang/bore).

Request:  /var/lib/venom/router/requests/<uuid>.json
Status:   /var/lib/venom/router/status/<server_uuid>.json
Logs:     /var/lib/venom/router/logs/<server_uuid>.log
Health:   /var/lib/venom/router/health
"""

from __future__ import annotations

import io
import json
import os
import platform
import re
import shutil
import signal
import subprocess
import sys
import tarfile
import threading
import time
import urllib.request
from pathlib import Path

ROOT = Path(os.environ.get("VENOM_ROUTER_ROOT", "/var/lib/venom/router"))
REQUESTS = ROOT / "requests"
STATUS = ROOT / "status"
LOGS = ROOT / "logs"
PROCESSED = ROOT / "processed"
BIN = ROOT / "bin"
HEALTH = ROOT / "health"

TUNNELS: dict[str, dict] = {}
LOCK = threading.Lock()
STOP = False


def ensure_dirs() -> None:
    for directory in (ROOT, REQUESTS, STATUS, LOGS, PROCESSED, BIN):
        directory.mkdir(parents=True, exist_ok=True)


def write_json(path: Path, payload: dict) -> None:
    temporary = path.with_suffix(path.suffix + ".new")
    temporary.write_text(json.dumps(payload, separators=(",", ":")))
    os.replace(temporary, path)


def append_log(server_uuid: str, line: str) -> None:
    try:
        with (LOGS / f"{server_uuid}.log").open("a", encoding="utf-8", errors="replace") as handle:
            handle.write(line.rstrip() + "\n")
    except OSError:
        pass


def tail(server_uuid: str, lines: int = 60) -> str:
    path = LOGS / f"{server_uuid}.log"
    if not path.is_file():
        return ""
    try:
        content = path.read_text(encoding="utf-8", errors="replace").splitlines()
    except OSError:
        return ""
    return "\n".join(content[-lines:])


def write_status(server_uuid: str, request_id: str, provider: str, status: str, address: str | None = None, error: str | None = None, target: dict | None = None) -> dict:
    payload = {
        "request_id": request_id,
        "provider": provider,
        "status": status,
        "address": address,
        "error": error,
        "target": target or {},
        "logs": tail(server_uuid),
        "updated_at": int(time.time()),
    }
    write_json(STATUS / f"{server_uuid}.json", payload)
    return payload


def arch_name() -> str:
    machine = platform.machine().lower()
    return {
        "x86_64": "x86_64-unknown-linux-musl",
        "amd64": "x86_64-unknown-linux-musl",
        "aarch64": "aarch64-unknown-linux-musl",
        "arm64": "aarch64-unknown-linux-musl",
    }.get(machine, "")


def ensure_bore() -> str:
    target = BIN / "bore"
    if target.is_file() and os.access(target, os.X_OK):
        return str(target)

    arch = arch_name()
    if not arch:
        raise RuntimeError("Bore auto-install supports Linux x86_64 and ARM64 only.")

    request = urllib.request.Request(
        "https://api.github.com/repos/ekzhang/bore/releases/latest",
        headers={"User-Agent": "Venom-Router/1.0", "Accept": "application/vnd.github+json"},
    )
    with urllib.request.urlopen(request, timeout=30) as response:
        release = json.load(response)

    tag = str(release.get("tag_name", "")).lstrip("v")
    asset_name = f"bore-v{tag}-{arch}.tar.gz"
    asset = next((item for item in release.get("assets", []) if item.get("name") == asset_name), None)
    if not asset:
        raise RuntimeError(f"Bore release {tag} has no asset for {arch}.")

    with urllib.request.urlopen(asset["browser_download_url"], timeout=120) as response:
        archive = response.read()

    with tarfile.open(fileobj=io.BytesIO(archive), mode="r:gz") as tar:
        member = next((item for item in tar.getmembers() if item.isfile() and os.path.basename(item.name) == "bore"), None)
        if not member:
            raise RuntimeError("Bore archive did not contain the executable.")
        stream = tar.extractfile(member)
        if not stream:
            raise RuntimeError("Could not read the Bore executable from its archive.")
        binary = stream.read()

    temporary = target.with_suffix(".new")
    temporary.write_bytes(binary)
    os.chmod(temporary, 0o755)
    os.replace(temporary, target)
    return str(target)


def validate_request(payload: dict) -> tuple[str, str, str, str, str, int | None]:
    request_id = str(payload.get("id", ""))
    if not re.fullmatch(r"[a-f0-9-]{8,64}", request_id, re.I):
        raise ValueError("Invalid request id.")
    action = str(payload.get("action", ""))
    if action not in ("start", "stop", "status"):
        raise ValueError("Invalid action.")
    provider = str(payload.get("provider", "pinggy"))
    if provider not in ("bore", "pinggy"):
        raise ValueError("Only the Bore and Pinggy providers are handled by this helper.")

    server_uuid = str(payload.get("server_uuid", ""))
    if not re.fullmatch(r"[a-f0-9-]{8,64}", server_uuid, re.I):
        raise ValueError("Invalid server UUID.")

    target_host = str(payload.get("target_host", "")).strip()
    target_port = payload.get("target_port")
    if action == "start":
        if not re.fullmatch(r"[A-Za-z0-9._:-]{1,255}", target_host):
            raise ValueError("Invalid target host.")
        try:
            target_port = int(target_port)
        except (TypeError, ValueError):
            raise ValueError("Invalid target port.")
        if not 1 <= target_port <= 65535:
            raise ValueError("Target port must be between 1 and 65535.")

    return request_id, action, provider, server_uuid, target_host, target_port


def tunnel_alive(entry: dict) -> bool:
    process = entry.get("process")
    return bool(process and process.poll() is None)


def pinggy_command(target_host: str, target_port: int) -> tuple[list[str], dict]:
    ssh = shutil.which("ssh")
    if not ssh:
        raise RuntimeError("OpenSSH client is required for Pinggy routing. Install it with: apt-get install -y openssh-client")

    askpass = ROOT / "pinggy-askpass.sh"
    askpass.write_text("#!/bin/sh\nprintf '\\n'\n", encoding="utf-8")
    os.chmod(askpass, 0o700)

    environment = os.environ.copy()
    environment["SSH_ASKPASS"] = str(askpass)
    environment["SSH_ASKPASS_REQUIRE"] = "force"
    environment["DISPLAY"] = environment.get("DISPLAY", "venom:0")

    return [
        ssh,
        "-T",
        "-p", "443",
        "-o", "ConnectTimeout=20",
        "-o", "ConnectionAttempts=2",
        "-o", "RequestTTY=no",
        "-o", "BatchMode=no",
        "-o", "NumberOfPasswordPrompts=1",
        "-o", "PreferredAuthentications=password",
        "-o", "PasswordAuthentication=yes",
        "-o", "KbdInteractiveAuthentication=no",
        "-o", "PubkeyAuthentication=no",
        "-o", "StrictHostKeyChecking=accept-new",
        "-o", f"UserKnownHostsFile={ROOT / 'known_hosts'}",
        "-o", "ServerAliveInterval=20",
        "-o", "ServerAliveCountMax=3",
        "-o", "ExitOnForwardFailure=yes",
        "-R0:" + target_host + ":" + str(target_port),
        "tcp@free.pinggy.io",
    ], environment


def start_tunnel(server_uuid: str, request_id: str, provider: str, target_host: str, target_port: int) -> dict:
    with LOCK:
        existing = TUNNELS.get(server_uuid)
        if existing and tunnel_alive(existing) and existing.get("provider") == provider:
            existing["request_id"] = request_id
            existing["target"] = {"host": target_host, "port": target_port}
            return write_status(
                server_uuid,
                request_id,
                provider,
                "running" if existing.get("address") else "starting",
                existing.get("address"),
                target={"host": target_host, "port": target_port},
            )
        if existing:
            stop_entry(existing)
            TUNNELS.pop(server_uuid, None)

    environment = None
    try:
        if provider == "bore":
            command = [
                ensure_bore(),
                "local",
                str(target_port),
                "--local-host", target_host,
                "--to", "bore.pub",
            ]
        else:
            command, environment = pinggy_command(target_host, target_port)
    except Exception as exception:  # noqa: BLE001 - reported to the panel
        label = "Bore" if provider == "bore" else "Pinggy"
        append_log(server_uuid, f"{label} setup failed: {exception}")
        return write_status(server_uuid, request_id, provider, "failed", error=f"Could not start {label}: {exception}")

    append_log(server_uuid, f"Starting {provider} tunnel to {target_host}:{target_port}")
    process = subprocess.Popen(
        command,
        stdin=subprocess.DEVNULL,
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
        bufsize=1,
        start_new_session=True,
        env=environment,
    )
    entry = {
        "process": process,
        "provider": provider,
        "address": None,
        "lines": [],
        "started": int(time.time()),
        "request_id": request_id,
        "target": {"host": target_host, "port": target_port},
    }
    with LOCK:
        TUNNELS[server_uuid] = entry

    def collect() -> None:
        assert process.stdout is not None
        try:
            for raw in process.stdout:
                line = re.sub(r"\x1b\[[0-9;]*m", "", raw.rstrip())
                append_log(server_uuid, line)
                with LOCK:
                    entry["lines"].append(line)
                    entry["lines"] = entry["lines"][-100:]
                    if provider == "bore":
                        match = re.search(r"bore\.pub:\s*(\d{2,5})", line, re.I)
                        if match:
                            entry["address"] = f"bore.pub:{match.group(1)}"
                    else:
                        match = re.search(r"tcp://([A-Za-z0-9.-]+\.[A-Za-z]{2,}):(\d{2,5})", line, re.I)
                        if match:
                            entry["address"] = match.group(1) + ":" + match.group(2)
        except Exception as exception:  # noqa: BLE001 - collector must never kill the daemon
            append_log(server_uuid, f"{provider} output error: {exception}")

    threading.Thread(target=collect, daemon=True).start()

    deadline = time.time() + 30
    while time.time() < deadline:
        if entry.get("address"):
            return write_status(
                server_uuid,
                request_id,
                provider,
                "running",
                entry["address"],
                target={"host": target_host, "port": target_port},
            )
        if process.poll() is not None:
            detail = "\n".join(entry["lines"][-30:]) or f"{provider} exited without returning a port."
            append_log(server_uuid, f"{provider} exited with code {process.returncode}: {detail}")
            with LOCK:
                TUNNELS.pop(server_uuid, None)
            return write_status(
                server_uuid,
                request_id,
                provider,
                "failed",
                error=f"{provider} exited: {detail[-1500:]}",
            )
        time.sleep(0.2)

    return write_status(
        server_uuid,
        request_id,
        provider,
        "starting",
        entry.get("address"),
        error=None,
        target={"host": target_host, "port": target_port},
    )


def stop_entry(entry: dict) -> None:
    process = entry.get("process")
    if not process:
        return
    if process.poll() is None:
        try:
            process.terminate()
            process.wait(timeout=5)
        except Exception:  # noqa: BLE001 - force kill as a last resort
            try:
                process.kill()
            except Exception:
                pass


def stop_tunnel(server_uuid: str, request_id: str, provider: str) -> dict:
    with LOCK:
        entry = TUNNELS.pop(server_uuid, None)
    if entry:
        stop_entry(entry)
        provider = str(entry.get("provider") or provider)
        append_log(server_uuid, f"{provider} tunnel stopped.")
    return write_status(server_uuid, request_id, provider, "stopped")


def status_for(server_uuid: str, request_id: str, provider: str) -> dict:
    with LOCK:
        entry = TUNNELS.get(server_uuid)
        if entry and tunnel_alive(entry):
            return write_status(
                server_uuid,
                request_id,
                str(entry.get("provider") or provider),
                "running" if entry.get("address") else "starting",
                entry.get("address"),
            )
    previous = None
    path = STATUS / f"{server_uuid}.json"
    if path.is_file():
        try:
            previous = json.loads(path.read_text())
        except (OSError, json.JSONDecodeError):
            previous = None
    return write_status(
        server_uuid,
        request_id,
        str((previous or {}).get("provider") or provider),
        "stopped",
        address=None,
        target=(previous or {}).get("target"),
    )


def process_request(path: Path) -> None:
    try:
        payload = json.loads(path.read_text())
        request_id, action, provider, server_uuid, target_host, target_port = validate_request(payload)
        if action == "start":
            start_tunnel(server_uuid, request_id, provider, target_host, target_port)
        elif action == "stop":
            stop_tunnel(server_uuid, request_id, provider)
        else:
            status_for(server_uuid, request_id, provider)
    except Exception as exception:  # noqa: BLE001 - keep the daemon alive
        try:
            payload = json.loads(path.read_text())
            server_uuid = str(payload.get("server_uuid", "unknown"))
            request_id = str(payload.get("id", ""))
            append_log(server_uuid, f"Request failed: {exception}")
            write_status(server_uuid, request_id, "bore", "failed", error=str(exception))
        except Exception:
            pass
    finally:
        try:
            path.replace(PROCESSED / f"{path.name}.done")
        except OSError:
            try:
                path.unlink()
            except OSError:
                pass


def loop_once() -> None:
    for path in sorted(REQUESTS.glob("*.json")):
        process_request(path)


def refresh_statuses() -> None:
    with LOCK:
        entries = list(TUNNELS.items())
    for server_uuid, entry in entries:
        provider = str(entry.get("provider") or "pinggy")
        if tunnel_alive(entry):
            write_status(
                server_uuid,
                str(entry.get("request_id", "refresh")),
                provider,
                "running" if entry.get("address") else "starting",
                entry.get("address"),
                target=entry.get("target"),
            )
        else:
            with LOCK:
                TUNNELS.pop(server_uuid, None)
            write_status(server_uuid, "refresh", provider, "stopped")


def shutdown(*_args) -> None:
    global STOP
    STOP = True


def main() -> int:
    ensure_dirs()
    signal.signal(signal.SIGTERM, shutdown)
    signal.signal(signal.SIGINT, shutdown)

    watch = "--once" not in sys.argv
    last_refresh = 0.0

    while not STOP:
        try:
            HEALTH.write_text(str(int(time.time())))
        except OSError:
            pass

        loop_once()

        if time.time() - last_refresh > 10:
            refresh_statuses()
            last_refresh = time.time()

        if not watch:
            break

        time.sleep(0.5)

    with LOCK:
        entries = list(TUNNELS.values())
        TUNNELS.clear()
    for entry in entries:
        stop_entry(entry)

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
