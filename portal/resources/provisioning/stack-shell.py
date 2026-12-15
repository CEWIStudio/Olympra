"""One bounded PTY relay per user. Only Docker exec receives keystrokes."""
import fcntl
import os
import pathlib
import re
import select
import shlex
import socket
import subprocess
import sys
import time


# The automation key deliberately prohibits SSH PTYs. Allocate the terminal
# only for the pinned docker exec process. EOF on the SSH pipe closes it.
DOCKER_PTY = r"""
import os, pty, secrets, select, signal, subprocess, sys, termios, time
marker = 'OLYMPRA_TTY=' + secrets.token_hex(24)
cleanup = r'''
for env in /proc/[0-9]*/environ; do
  if tr '\000' '\n' < "$env" 2>/dev/null | grep -Fxq "$1"; then
    pid=${env%/environ}
    pid=${pid##*/}
    if [ "$pid" -gt 1 ]; then kill -KILL "$pid" 2>/dev/null || :; fi
  fi
done
'''
docker = ['/usr/bin/docker', 'exec', '--user', '65534:65534']
probe = r'''tr '\000' '\n' < /proc/$$/environ | grep -Fxq OLYMPRA_TTY=probe'''
subprocess.run(docker+['-e','OLYMPRA_TTY=probe',sys.argv[1], '/bin/sh', '-c', probe], check=True, timeout=5)
pid, master = pty.fork()
if pid == 0:
    termios.tcsetwinsize(0, (24, 80))
    os.execv(docker[0], docker+['-it','-e',marker,'-e','TERM=xterm-256color',
             '-e','HISTFILE=/dev/null',sys.argv[1],'/bin/sh','-i'])
end = time.monotonic() + 905
try:
    while time.monotonic() < end:
        for src in select.select([0,master],[],[],2)[0]:
            data = os.read(src,8192)
            if not data:
                sys.exit(0)
            dest = master if src == 0 else 1
            while data:
                data = data[os.write(dest,data):]
except OSError:
    pass
finally:
    os.close(master)
    if not os.waitpid(pid,os.WNOHANG)[0]:
        os.kill(pid, signal.SIGKILL)
        os.waitpid(pid,0)
    subprocess.run(docker+[sys.argv[1], '/bin/sh', '-c', cleanup, 'cleanup', marker],
                   stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, timeout=5)
"""


def relay(listener, process):
    output = process.stdout.fileno()
    start = seen = typed = time.monotonic()
    while process.poll() is None:
        now = time.monotonic()
        if now - start > 900 or now - seen > 15 or now - typed > 300:
            break
        if not select.select([listener], [], [], 1)[0]:
            continue
        conn, _ = listener.accept()
        with conn:
            conn.settimeout(2)
            data = conn.makefile('rb').read(8194)
            if not data or data[0:1] != b'+' or len(data) > 8193:
                break
            seen = time.monotonic()
            if len(data) > 1:
                typed = seen
                process.stdin.write(data[1:])
                process.stdin.flush()
            chunk = b''
            if select.select([output], [], [], 0.04)[0]:
                chunk = os.read(output, 32768)
                if not chunk:
                    break
            conn.sendall(b'+' + chunk)


def start():
    host, uuid, service, directory, path, user = sys.argv[1:]
    if not all(re.fullmatch('[a-zA-Z0-9][a-zA-Z0-9_.-]{0,99}', s) for s in (uuid, service)):
        return 1
    os.umask(0o077)
    lock = open('/run/olympra-keys/terminal-' + user + '.lock', 'a')
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        return 2
    ssh = ['ssh', '-F', '/dev/null', '-e', 'none', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
           '-o', 'ConnectTimeout=5', '-o', 'IdentitiesOnly=yes', '-o', 'ClearAllForwardings=yes',
           '-o', 'UserKnownHostsFile='+directory+'/known_hosts', '-i', directory+'/ansible_ed25519']
    destination = 'olympra-automation@'+host
    check = pathlib.Path(__file__).with_name('stack-shell-target.py').read_bytes()
    result = subprocess.run([*ssh, '-T', destination, 'sudo', '-n', 'python3', '-', uuid, service],
                            input=check, capture_output=True, timeout=16)
    cid = result.stdout.decode().strip()
    if result.returncode or not re.fullmatch('[a-f0-9]{64}', cid):
        return 1
    # No user-supplied arguments, host shell fallback, SSH escapes or forwarding.
    command = 'sudo -n python3 -I -c '+shlex.quote(DOCKER_PTY)+' '+cid
    with socket.socket(socket.AF_UNIX) as listener:
        listener.bind(path)
        listener.listen(1)
        if os.fork():
            return 0
        os.setsid()
        with open(os.devnull, 'r+b') as null:
            for fd in (0, 1, 2):
                os.dup2(null.fileno(), fd)
        try:
            with subprocess.Popen([*ssh, '-T', destination, command], stdin=subprocess.PIPE,
                                  stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as process:
                try:
                    os.set_blocking(process.stdin.fileno(), False)
                    relay(listener, process)
                finally:
                    process.stdin.close()
                    try:
                        process.wait(timeout=8)
                    except subprocess.TimeoutExpired:
                        process.kill()
        finally:
            os.unlink(path)
    return 0


if __name__ == '__main__':
    sys.exit(start())
