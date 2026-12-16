#!/usr/bin/env python3
"""
engine/hardware_profiler.py — TICKET-012
يكتشف مواصفات السيرفر ويخزّنها في server_profile table.
"""

from __future__ import annotations

import json
import os
import socket
import sqlite3
import subprocess
import sys
from pathlib import Path

DB_PATH = Path(os.environ.get("RAAD_INSTALL_DIR", "/opt/raad")) / "data" / "metrics.db"


def get_cpu_cores() -> int:
    try:
        return int(subprocess.check_output(["nproc"]).decode().strip())
    except (OSError, subprocess.CalledProcessError, ValueError):
        return os.cpu_count() or 1


def get_ram_mb() -> int:
    with open("/proc/meminfo", encoding="utf-8") as f:
        for line in f:
            if line.startswith("MemTotal:"):
                return int(line.split()[1]) // 1024
    raise RuntimeError("Cannot read MemTotal from /proc/meminfo")


def get_disk_type(mount: str = "/") -> str:
    """Detect disk type via /sys/block/*/queue/rotational."""
    try:
        output = subprocess.check_output(
            ["df", "--output=source", mount], text=True
        ).splitlines()
        dev = output[1].strip()  # e.g. /dev/sda1
        dev_name = dev.split("/")[-1].rstrip("0123456789")

        rotational_path = Path(f"/sys/block/{dev_name}/queue/rotational")
        if rotational_path.exists():
            return "hdd" if rotational_path.read_text().strip() == "1" else "ssd"

        # NVMe detection
        if "nvme" in dev_name:
            return "nvme"
        return "ssd"
    except Exception:
        return "ssd"


def get_os_name() -> str:
    try:
        with open("/etc/os-release", encoding="utf-8") as f:
            for line in f:
                if line.startswith("PRETTY_NAME="):
                    return line.split("=", 1)[1].strip().strip('"')
    except FileNotFoundError:
        pass
    return sys.platform


def get_network_speed_mbps() -> int:
    """Estimate NIC speed in Mbps from /sys/class/net/*/speed."""
    try:
        speeds = []
        for iface in Path("/sys/class/net").iterdir():
            speed_file = iface / "speed"
            if speed_file.exists():
                try:
                    s = int(speed_file.read_text().strip())
                    if s > 0:
                        speeds.append(s)
                except ValueError:
                    pass
        return max(speeds) if speeds else 1000
    except Exception:
        return 1000


def profile_server() -> dict:
    return {
        "cpu_cores": get_cpu_cores(),
        "ram_mb": get_ram_mb(),
        "disk_type": get_disk_type(),
        "os_name": get_os_name(),
        "network_mbps": get_network_speed_mbps(),
    }


def save_to_db(profile: dict, db_path: Path | None = None) -> int:
    """Insert hardware profile into server_profile and persist extra keys in current_config.

    Note: server_profile has no network_mbps column (schema v1.1), so
    network_mbps is stored in current_config under the key 'server_network_mbps'.
    """
    db_path = db_path or DB_PATH
    db_path.parent.mkdir(parents=True, exist_ok=True)
    conn = sqlite3.connect(str(db_path))

    # 1. Insert core hardware row
    cursor = conn.execute(
        "INSERT INTO server_profile (cpu_cores, ram_mb, disk_type, os_name) "
        "VALUES (?, ?, ?, ?)",
        (profile["cpu_cores"], profile["ram_mb"], profile["disk_type"], profile["os_name"]),
    )
    row_id = cursor.lastrowid

    # 2. Persist network_mbps in current_config (server_profile table has no such column)
    conn.execute(
        "INSERT OR REPLACE INTO current_config (key, value) VALUES (?, ?)",
        ("server_network_mbps", str(profile["network_mbps"])),
    )

    conn.commit()
    conn.close()
    return row_id


def suggest_base_profile(ram_mb: int) -> str:
    if ram_mb < 4096:
        return "light"
    if ram_mb < 16384:
        return "medium"
    return "high"


def main() -> None:
    profile = profile_server()
    row_id = save_to_db(profile)

    suggested = suggest_base_profile(profile["ram_mb"])
    hostname = socket.gethostname()

    # Persist suggested PHP profile and hostname in current_config
    conn = sqlite3.connect(str(DB_PATH))
    conn.executemany(
        "INSERT OR REPLACE INTO current_config (key, value) VALUES (?, ?)",
        [
            ("suggested_php_profile", suggested),
            ("server_hostname", hostname),
        ],
    )
    conn.commit()
    conn.close()

    profile["suggested_php_profile"] = suggested
    profile["server_hostname"] = hostname
    profile["db_row_id"] = row_id
    print(json.dumps(profile, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
