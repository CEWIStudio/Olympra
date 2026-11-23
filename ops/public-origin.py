#!/usr/bin/env python3
"""Read the configured HTTPS authority without accepting Apache directives."""
import ipaddress
import re
import sys
from urllib.parse import urlsplit


def authority(env_text):
    values = [line.partition('=')[2].strip().strip('\"\'') for line in env_text.splitlines() if line.startswith('APP_URL=')]
    if len(values) != 1:
        raise ValueError('Precies één APP_URL vereist.')
    value = values[0]
    if re.search(r'\s|[\x00-\x1f\x7f]', value):
        raise ValueError('Ongeldige APP_URL.')
    parsed = urlsplit(value)
    if parsed.scheme != 'https' or parsed.port not in (None, 443, 8444) or parsed.username is not None or parsed.password is not None or parsed.path not in ('', '/') or parsed.query or parsed.fragment:
        raise ValueError('APP_URL moet https://host-of-ip met poort 443 of 8444 zijn.')
    host = parsed.hostname or ''
    if ':' in host:
        ipaddress.IPv6Address(host)
        host = '[' + host + ']'
    elif not re.fullmatch(r'[a-zA-Z0-9](?:[a-zA-Z0-9.-]*[a-zA-Z0-9])?', host):
        raise ValueError('Ongeldige hostnaam in APP_URL.')
    return host + (':8444' if parsed.port == 8444 else '')


if __name__ == '__main__':
    try:
        with open(sys.argv[1], encoding='utf-8') as source:
            print(authority(source.read()))
    except (ValueError, OSError) as error:
        sys.exit(str(error))
