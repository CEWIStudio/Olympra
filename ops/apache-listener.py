#!/usr/bin/env python3
"""Avoid duplicate Apache 443 listeners when Foreman changes its own ports."""
from pathlib import Path
import re
import subprocess
import sys


def needs_listener(texts):
    found = False
    for text in texts:
        for line in text.splitlines():
            match = re.match(r'^\s*Listen\s+(\S+)', line, re.I)
            if not match:
                continue
            binding = match[1]
            if binding == '443':
                found = True
            elif binding.endswith(':443'):
                raise ValueError('Specifieke bestaande 443-binding: controleer Apache handmatig.')
    return not found


if __name__ == '__main__':
    result = subprocess.run(['apache2ctl', '-t', '-D', 'DUMP_INCLUDES'], capture_output=True, text=True, check=True)
    files = set(re.findall(r'(/etc/apache2/[^\s]+)', result.stdout + result.stderr))
    texts = [Path(name).read_text() for name in files if Path(name).is_file()]
    if not texts:
        sys.exit('Geen Apache-includes gevonden; geen onzekere listener toevoegen.')
    if needs_listener(texts):
        print('Listen 443')
