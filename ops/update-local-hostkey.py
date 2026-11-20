#!/usr/bin/env python3
"""Refresh only the hub's local SSH aliases; caller holds flock on known_hosts."""
import pathlib
import re
import sys
import os


def merge_local_key(content, public_key):
    public_key = public_key.strip()
    if not re.fullmatch(r"ssh-ed25519 [A-Za-z0-9+/=]+(?: [^\r\n]*)?", public_key):
        raise ValueError("Invalid local SSH host public key")
    aliases = {"host.docker.internal", "127.0.0.1"}
    result = []
    for line in content.splitlines():
        parts = line.split(maxsplit=1)
        if len(parts) == 2 and not line.startswith(("#", "@")):
            remaining = [host for host in parts[0].split(",") if host not in aliases]
            if not remaining:
                continue
            if len(remaining) != len(parts[0].split(",")):
                line = ",".join(remaining) + " " + parts[1]
        result.append(line)
    result.append("host.docker.internal,127.0.0.1 " + public_key)
    return "\n".join(result) + "\n"


if __name__ == "__main__":
    path = pathlib.Path(sys.argv[1])
    key = pathlib.Path(sys.argv[2]).read_text()
    descriptor = os.open(path, os.O_RDWR | getattr(os, "O_NOFOLLOW", 0))
    with os.fdopen(descriptor, "r+", encoding="utf-8") as stream:
        content = stream.read(2 * 1024 * 1024 + 1)
        if len(content) > 2 * 1024 * 1024:
            raise ValueError("known_hosts is too large")
        updated = merge_local_key(content, key)
        stream.seek(0)
        stream.write(updated)
        stream.truncate()
