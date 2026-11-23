#!/usr/bin/python3
"""Publish the hub's system Docker container summary for the inventory account."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time


DIRECTORY = Path('/run/olympra-docker-inventory')
FORMAT = '{"Names":{{json .Names}},"Image":{{json .Image}},"Status":{{json .Status}},"Ports":{{json .Ports}}}'


def collect():
    result = subprocess.run(
        ['/usr/bin/docker', '--host', 'unix:///run/docker.sock', 'ps', '--all', '--format', FORMAT],
        env={'PATH': '/usr/bin:/bin', 'HOME': '/root'},
        capture_output=True, text=True, check=True, timeout=10,
    )
    if len(result.stdout.encode()) > 400_000:
        raise ValueError('Docker inventory exceeds its size limit')
    return {
        'observedAt': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()),
        'containers': [json.loads(line) for line in result.stdout.splitlines()],
    }


def publish(directory=DIRECTORY):
    data = collect()
    temporary = None
    try:
        with tempfile.NamedTemporaryFile(mode='w', encoding='utf-8', dir=directory, delete=False) as handle:
            temporary = Path(handle.name)
            json.dump(data, handle, ensure_ascii=False)
            os.fchmod(handle.fileno(), 0o640)
        temporary.replace(directory / 'inventory.json')
    finally:
        if temporary is not None:
            temporary.unlink(missing_ok=True)


if __name__ == '__main__':
    publish()
