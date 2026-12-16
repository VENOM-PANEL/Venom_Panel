#!/usr/bin/env python3
"""Venom services helper.

Runs as root and watches /var/lib/venom/services/requests for whitelisted
database engine install/status requests. The panel runs unprivileged, writes a
JSON request, and polls the matching status file. No caller-provided shell
strings are ever executed.
"""

import json
import os
import re
import secrets
import shutil
import subprocess
import sys
import time
from pathlib import Path

ROOT = Path(os.environ.get("VENOM_SERVICES_ROOT", "/var/lib/venom/services"))
REQUESTS = ROOT / "requests"
STATUS = ROOT / "status"
STATE = ROOT / "state.json"
LOG = ROOT / "helper.log"

ENGINES = {
    "mariadb": {
        "label": "MariaDB / MySQL",
        "packages": ["mariadb-server", "mariadb-client"],
        "services": ["mariadb", "mysql"],
        "port": 3306,
        "panel_host": True,
    },
    "postgresql": {
        "label": "PostgreSQL",
        "packages": ["postgresql", "postgresql-client"],
        "services": ["postgresql"],
        "port": 5432,
        "panel_host": False,
    },
    "redis": {
        "label": "Redis",
        "packages": ["redis-server"],
        "services": ["redis-server", "redis"],
        "port": 6379,
        "panel_host": False,
    },
}

NAME_RE = re.compile(r"^[A-Za-z0-9_]{3,32}$")


def log(message):
    line = f"{time.strftime('%Y-%m-%dT%H:%M:%S')} {message}"
    print(line, flush=True)
    try:
        with open(LOG, "a", encoding="utf-8") as handle:
            handle.write(line + "\n")
    except OSError:
        pass


def run(command, timeout=900, input_text=None):
    try:
        result = subprocess.run(
            command,
            input=input_text,
            text=True,
            capture_output=True,
            timeout=timeout,
        )
        return result.returncode, (result.stdout or "").strip(), (result.stderr or "").strip()
    except FileNotFoundError:
        return 127, "", f"{command[0]} is not installed"
    except subprocess.TimeoutExpired:
        return 124, "", "command timed out"


def write_json(path: Path, payload, mode=0o640):
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_suffix(path.suffix + ".tmp")
    with open(temporary, "w", encoding="utf-8") as handle:
        json.dump(payload, handle, indent=2)
        handle.write("\n")
    os.chmod(temporary, mode)
    try:
        os.chown(temporary, 0, 33)
    except OSError:
        pass
    os.replace(temporary, path)


def service_active(services):
    for service in services:
        code, out, _ = run(["systemctl", "is-active", service], timeout=10)
        if out.strip() == "active":
            return service, True

    return services[0] if services else "", False


def mysql_ready():
    for _ in range(30):
        code, _, _ = run(["mysqladmin", "--protocol=socket", "ping", "--silent"], timeout=10)
        if code == 0:
            return True
        # Fall back to a plain SELECT when mysqladmin is unavailable.
        code, _, _ = run(["mysql", "-N", "-e", "SELECT 1"], timeout=10)
        if code == 0:
            return True
        time.sleep(2)

    return False


def engine_status(engine):
    info = ENGINES[engine]
    service, active = service_active(info["services"])
    version = ""
    if engine in ("mariadb",):
        code, out, _ = run(["mysql", "--version"], timeout=10)
        version = out if code == 0 else ""
    elif engine == "postgresql":
        code, out, _ = run(["psql", "--version"], timeout=10)
        version = out if code == 0 else ""
    elif engine == "redis":
        code, out, _ = run(["redis-server", "--version"], timeout=10)
        version = out if code == 0 else ""

    return {
        "engine": engine,
        "label": info["label"],
        "installed": bool(shutil.which("mysql") if engine == "mariadb" else shutil.which("psql") if engine == "postgresql" else shutil.which("redis-server")),
        "active": active,
        "service": service,
        "port": info["port"],
        "version": version,
        "panel_host": info["panel_host"],
    }


def snapshot():
    return {
        "updated": int(time.time()),
        "engines": {engine: engine_status(engine) for engine in ENGINES},
    }


def sql_quote(value):
    return str(value).replace("\\", "\\\\").replace("'", "''")


def install_mariadb(request):
    user = str(request.get("username") or "venom_panel")
    password = str(request.get("password") or "")
    database = str(request.get("database") or "venom_panel")

    if not NAME_RE.match(user) or not NAME_RE.match(database):
        return {"ok": False, "message": "The database name and username must be 3-32 letters, numbers or underscores."}
    if len(password) < 16 or len(password) > 128:
        return {"ok": False, "message": "The generated password is not valid."}

    code, out, err = run(["apt-get", "update", "-qq"], timeout=600)
    if code != 0:
        return {"ok": False, "message": f"apt-get update failed: {err or out}"}

    env = os.environ.copy()
    env["DEBIAN_FRONTEND"] = "noninteractive"
    try:
        result = subprocess.run(
            ["apt-get", "install", "-y", "-qq", "--no-install-recommends", *ENGINES["mariadb"]["packages"]],
            text=True,
            capture_output=True,
            timeout=1800,
            env=env,
        )
        code, out, err = result.returncode, (result.stdout or "").strip(), (result.stderr or "").strip()
    except subprocess.TimeoutExpired:
        return {"ok": False, "message": "The MariaDB package install timed out."}

    if code != 0:
        return {"ok": False, "message": f"MariaDB install failed: {err or out}"}

    run(["systemctl", "enable", "--now", "mariadb"], timeout=120)
    if not mysql_ready():
        run(["systemctl", "enable", "--now", "mysql"], timeout=120)
    if not mysql_ready():
        return {"ok": False, "message": "MariaDB was installed but the server did not become ready."}

    sql = f"""
CREATE DATABASE IF NOT EXISTS `{database}`;
CREATE USER IF NOT EXISTS '{sql_quote(user)}'@'127.0.0.1' IDENTIFIED BY '{sql_quote(password)}';
ALTER USER '{sql_quote(user)}'@'127.0.0.1' IDENTIFIED BY '{sql_quote(password)}';
GRANT ALL PRIVILEGES ON *.* TO '{sql_quote(user)}'@'127.0.0.1' WITH GRANT OPTION;
CREATE USER IF NOT EXISTS '{sql_quote(user)}'@'localhost' IDENTIFIED BY '{sql_quote(password)}';
ALTER USER '{sql_quote(user)}'@'localhost' IDENTIFIED BY '{sql_quote(password)}';
GRANT ALL PRIVILEGES ON *.* TO '{sql_quote(user)}'@'localhost' WITH GRANT OPTION;
FLUSH PRIVILEGES;
"""
    code, out, err = run(["mysql", "--protocol=socket"], timeout=60, input_text=sql)
    if code != 0:
        return {"ok": False, "message": f"MariaDB user setup failed: {err or out}"}

    # Verify the exact credentials the panel will use.
    code, out, err = run(
        ["mysql", "-h", "127.0.0.1", "-P", "3306", "-u", user, f"-p{password}", "-N", "-e", "SELECT 1"],
        timeout=30,
    )
    if code != 0:
        return {"ok": False, "message": f"Could not log in with the new database user: {err or out}"}

    return {
        "ok": True,
        "message": "MariaDB is installed and the panel database user can log in.",
        "engine": "mariadb",
        "host": "127.0.0.1",
        "port": 3306,
        "username": user,
        "password": password,
        "database": database,
    }


def install_generic(engine):
    info = ENGINES[engine]
    env = os.environ.copy()
    env["DEBIAN_FRONTEND"] = "noninteractive"

    code, out, _ = run(["apt-get", "update", "-qq"], timeout=600)
    if code != 0:
        return {"ok": False, "message": "apt-get update failed."}

    try:
        result = subprocess.run(
            ["apt-get", "install", "-y", "-qq", "--no-install-recommends", *info["packages"]],
            text=True,
            capture_output=True,
            timeout=1800,
            env=env,
        )
    except subprocess.TimeoutExpired:
        return {"ok": False, "message": f"{info['label']} install timed out."}

    if result.returncode != 0:
        return {"ok": False, "message": f"{info['label']} install failed: {(result.stderr or result.stdout or '').strip()}"}

    for service in info["services"]:
        code, _, _ = run(["systemctl", "enable", "--now", service], timeout=120)
        if code == 0:
            break

    status = engine_status(engine)
    if not status["active"]:
        return {"ok": False, "message": f"{info['label']} was installed but the service is not active."}

    return {"ok": True, "message": f"{info['label']} is installed and running.", "engine": engine}


def handle(request):
    action = str(request.get("action") or "status")
    engine = str(request.get("engine") or "mariadb")

    if action == "status":
        return {"ok": True, "message": "Service status.", **snapshot()}

    if engine not in ENGINES:
        return {"ok": False, "message": "Unsupported database engine."}

    if engine == "mariadb":
        return install_mariadb(request)

    return install_generic(engine)


def process(path: Path):
    try:
        payload = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as exception:
        log(f"bad request {path.name}: {exception}")
        path.unlink(missing_ok=True)
        return

    identifier = str(payload.get("id") or path.stem)
    log(f"processing {identifier} ({payload.get('engine')}/{payload.get('action')})")
    try:
        result = handle(payload)
    except Exception as exception:  # keep the watcher alive
        result = {"ok": False, "message": f"Unexpected helper error: {exception}"}

    result.update({"id": identifier, "finished": int(time.time())})
    write_json(STATUS / f"{identifier}.json", result)

    if result.get("ok") and payload.get("action") == "install":
        state = snapshot()
        state["last_install"] = {key: value for key, value in result.items() if key != "password"}
        write_json(STATE, state)

    log(f"finished {identifier}: {'ok' if result.get('ok') else 'failed'}")
    path.unlink(missing_ok=True)


def main():
    watch = "--watch" in sys.argv
    ROOT.mkdir(parents=True, exist_ok=True)
    REQUESTS.mkdir(parents=True, exist_ok=True)
    STATUS.mkdir(parents=True, exist_ok=True)
    os.chmod(REQUESTS, 0o770)
    os.chmod(STATUS, 0o770)
    for directory in (REQUESTS, STATUS):
        try:
            os.chown(directory, 0, 33)
        except OSError:
            pass

    if not STATE.exists():
        write_json(STATE, snapshot(), mode=0o644)

    if not watch:
        write_json(STATE, snapshot(), mode=0o644)
        return 0

    log("Venom services helper watching for requests")
    while True:
        try:
            for path in sorted(REQUESTS.glob("*.json")):
                process(path)
            write_json(STATE, snapshot(), mode=0o644)
        except Exception as exception:
            log(f"watcher error: {exception}")
        time.sleep(2)


if __name__ == "__main__":
    raise SystemExit(main())
