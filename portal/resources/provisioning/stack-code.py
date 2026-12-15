"""Runs after stack-shell-target.py, as one isolated Python process on the deployment VM."""
import json
import os
import re
import stat
import sys

SOURCE = re.compile(r'[A-Za-z0-9_@+\[\]()-][A-Za-z0-9_@+.\[\]()-]{0,149}')
EXTENSIONS = set('js jsx mjs cjs ts tsx vue svelte php py rb go rs java kt cs c cpp h hpp sh html css scss less sql graphql md'.split())
SKIP = {'node_modules', 'vendor', 'secrets', 'credentials', 'keys', 'storage', 'uploads', 'logs', '__pycache__'}
LIMIT = 256 * 1024


def allowed(name):
    return (SOURCE.fullmatch(name) and name.lower() not in SKIP
            and not re.search(r'(^|[._-])(env|secrets?|credentials?|passwords?|private[_-]?key)([._-]|$)', name, re.I))


def enter(container):
    # Pin the container filesystem before verifying that the PID still belongs to this instance.
    pid = container['State']['Pid']
    if pid <= 1:
        sys.exit(1)
    root = os.open(f'/proc/{pid}/root', os.O_DIRECTORY | os.O_RDONLY)
    current = json.loads(docker('inspect', container['Id']))[0]
    if (current['State']['Pid'] != pid or current['State']['StartedAt'] != container['State']['StartedAt']
            or os.path.samestat(os.fstat(root), os.stat('/'))):
        sys.exit(1)
    sys.path.clear()
    os.fchdir(root)
    os.close(root)
    os.chroot('.')
    os.chdir('/')
    os.setgroups([])
    os.setgid(65534)
    os.setuid(65534)


def browse(container, path):
    work = container['Config'].get('WorkingDir', '').rstrip('/')
    permitted = ('/app', '/opt', '/srv', '/code', '/workspace', '/usr/src', '/var/www', '/usr/share/nginx/html')
    roots = [work] if any(work == p or work.startswith(p+'/') for p in permitted) else []
    roots.extend(['/app', '/usr/src/app', '/var/www/html', '/usr/share/nginx/html', '/code', '/workspace'])
    mounts = {m['Destination'].rstrip('/') for m in container['Mounts']}
    parts = path.split('/') if path else []
    if len(parts) > 24 or not all(allowed(p) for p in parts):
        sys.exit(1)
    device = os.stat('/').st_dev

    def inspect_path(p):
        info = os.lstat(p)
        if p in mounts or info.st_dev != device or stat.S_ISLNK(info.st_mode):
            raise PermissionError
        if stat.S_ISDIR(info.st_mode):
            return 'dir'
        if (stat.S_ISREG(info.st_mode) and info.st_size <= LIMIT
                and p.rsplit('.', 1)[-1].lower() in EXTENSIONS):
            return 'file'
        raise PermissionError

    # Walk one component at a time. Never resolve a supplied path via a shell.
    for root in roots:
        try:
            os.chdir('/')
            for name in root[1:].split('/'):
                if not allowed(name) or inspect_path(name) != 'dir':
                    raise PermissionError
                descend(name, device, mounts)
            break
        except OSError:
            continue
    else:
        return {'unavailable': True}
    for i, name in enumerate(parts):
        if inspect_path(name) == 'dir':
            descend(name, device, mounts)
        elif i == len(parts)-1:
            fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
            info = os.fstat(fd)
            if not stat.S_ISREG(info.st_mode) or info.st_dev != device:
                sys.exit(1)
            with os.fdopen(fd, 'rb') as stream:
                raw = stream.read(LIMIT+1)
            if len(raw) > LIMIT or b'\0' in raw:
                sys.exit(1)
            return {'content': raw.decode('utf-8')}
        else:
            sys.exit(1)
    entries = []
    with os.scandir('.') as listing:
        for index, item in enumerate(listing):
            if index >= 4096 or len(entries) >= 500:
                return {'overflow': True}
            if not allowed(item.name) or os.path.join(os.getcwd(), item.name) in mounts:
                continue
            try:
                entries.append({'name': item.name, 'type': inspect_path(item.name)})
            except OSError:
                continue
    return {'entries': sorted(entries, key=lambda e: (e['type'], e['name'].lower()))}


def descend(name, device, mounts):
    fd = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        if os.fstat(fd).st_dev != device or os.path.join(os.getcwd(), name) in mounts:
            raise PermissionError
        os.fchdir(fd)
    finally:
        os.close(fd)


if __name__ == '__main__':
    uuid, service, encoded = sys.argv[1:]
    container = resolve_target(uuid, service)
    path = bytes.fromhex(encoded[1:]).decode('ascii')
    enter(container)
    print(json.dumps(browse(container, path)))
