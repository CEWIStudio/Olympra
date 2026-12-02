#!/usr/bin/env python3
import socket
import sys

payload = sys.stdin.buffer.read(16385)
if len(payload) > 16384:
    sys.exit(1)
with socket.socket(socket.AF_UNIX) as channel:
    channel.settimeout(15)
    channel.connect('/run/olympra-route-apply.sock')
    channel.sendall(payload)
    channel.shutdown(socket.SHUT_WR)
    with channel.makefile('rb') as response:
        sys.stdout.buffer.write(response.read(16385))
