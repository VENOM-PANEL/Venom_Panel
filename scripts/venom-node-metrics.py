#!/usr/bin/env python3
"""Venom node metrics helper.

Writes a small JSON snapshot of the host's CPU, memory, disk and load so the
panel (running as an unprivileged user) can display live node health without
shelling out or reading /proc itself.
"""

import argparse
import json
import os
import shutil
import socket
import sys
import time
from pathlib import Path

ROOT = Path(os.environ.get("VENOM_METRICS_ROOT", "/var/lib/venom/metrics"))
OUTPUT = ROOT / "node.json"


def _read_cpu():
    with open("/proc/stat", "r", encoding="utf-8") as handle:
        parts = handle.readline().split()
    values = [int(value) for value in parts[1:]]
    idle = values[3] + (values[4] if len(values) > 4 else 0)
    total = sum(values)
    return total, idle


def _memory():
    info = {}
    with open("/proc/meminfo", "r", encoding="utf-8") as handle:
        for line in handle:
            key, _, value = line.partition(":")
            if not value:
                continue
            info[key.strip()] = int(value.strip().split()[0]) * 1024
    total = info.get("MemTotal", 0)
    available = info.get("MemAvailable", info.get("MemFree", 0))
    used = max(0, total - available)
    swap_total = info.get("SwapTotal", 0)
    swap_free = info.get("SwapFree", 0)
    return {
        "total_bytes": total,
        "used_bytes": used,
        "available_bytes": available,
        "percent": round((used / total) * 100, 2) if total else 0.0,
        "swap_total_bytes": swap_total,
        "swap_used_bytes": max(0, swap_total - swap_free),
    }


def _disk(path="/"):
    usage = shutil.disk_usage(path)
    return {
        "path": path,
        "total_bytes": usage.total,
        "used_bytes": usage.used,
        "free_bytes": usage.free,
        "percent": round((usage.used / usage.total) * 100, 2) if usage.total else 0.0,
    }


def _load():
    try:
        one, five, fifteen = os.getloadavg()
    except OSError:
        one = five = fifteen = 0.0

    return {"one": round(one, 2), "five": round(five, 2), "fifteen": round(fifteen, 2)}


def _uptime():
    try:
        with open("/proc/uptime", "r", encoding="utf-8") as handle:
            return int(float(handle.readline().split()[0]))
    except (OSError, ValueError):
        return 0


def _cpu_percent(previous, current):
    if not previous:
        return 0.0

    total = current[0] - previous[0]
    idle = current[1] - previous[1]
    if total <= 0:
        return 0.0

    return round(max(0.0, min(100.0, (1 - idle / total) * 100)), 2)


def snapshot(previous_cpu=None):
    cpu = _read_cpu()
    memory = _memory()
    disk = _disk("/")
    docker_total = docker_running = 0

    docker_dir = Path("/var/lib/docker/containers")
    if docker_dir.is_dir():
        docker_total = sum(1 for entry in docker_dir.iterdir() if entry.is_dir())

    for status_file in Path("/var/lib/pterodactyl/volumes").glob("*/"):
        del status_file  # volumes are counted by Wings live data instead

    return {
        "timestamp": int(time.time()),
        "hostname": socket.gethostname(),
        "cpu": {
            "percent": _cpu_percent(previous_cpu, cpu),
            "count": os.cpu_count() or 1,
            "load": _load(),
        },
        "memory": memory,
        "disk": disk,
        "uptime_seconds": _uptime(),
        "docker": {
            "containers": docker_total,
            "running": docker_running,
        },
        "helper": "venom-node-metrics",
        "version": 1,
    }


def write_atomic(payload):
    ROOT.mkdir(parents=True, exist_ok=True)
    temporary = OUTPUT.with_suffix(".tmp")
    with open(temporary, "w", encoding="utf-8") as handle:
        json.dump(payload, handle, separators=(",", ":"))
        handle.write("\n")
        handle.flush()
        os.fsync(handle.fileno())

    os.chmod(temporary, 0o640)
    os.chown(temporary, 0, 33) if os.geteuid() == 0 else None
    os.replace(temporary, OUTPUT)


def main():
    parser = argparse.ArgumentParser(description="Venom node metrics helper")
    parser.add_argument("--watch", action="store_true", help="run continuously")
    parser.add_argument("--interval", type=float, default=5.0, help="seconds between snapshots")
    parser.add_argument("--once", action="store_true", help="write one snapshot and exit")
    args = parser.parse_args()

    if not args.watch or args.once:
        write_atomic(snapshot())
        return 0

    interval = max(1.0, float(args.interval))
    previous = _read_cpu()

    while True:
        try:
            current = _read_cpu()
            payload = snapshot(previous)
            previous = current
            write_atomic(payload)
        except Exception as exception:  # keep the watcher alive
            print(f"venom-node-metrics: {exception}", file=sys.stderr, flush=True)

        time.sleep(interval)


if __name__ == "__main__":
    raise SystemExit(main())
