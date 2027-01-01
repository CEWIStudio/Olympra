#!/usr/bin/python3 -I
"""Only run administrator-installed Compose profiles, never repository commands."""
import fcntl
import hashlib
import io
import shutil
import tarfile
import tempfile
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import time
import http.client

ROOT = Path('/etc/olympra/local-profiles')


def require(ok):
    if not ok:
        raise ValueError('Profile check failed')


def run(*args, timeout=10):
    return subprocess.run(args, check=True, timeout=timeout, capture_output=True,
                          text=True, env={'PATH': '/usr/bin:/bin', 'HOME': '/root'}).stdout.strip()


def sha(value):
    require(re.fullmatch('[a-f0-9]{40}', value))
    return value


def image(tag, revision):
    data = json.loads(run('docker', 'image', 'inspect', tag))[0]
    require(data['Config']['Labels'].get('org.opencontainers.image.revision') == revision)
    return data['Id']


def observe(project, services, port):
    ids = run('docker', 'ps', '-aq', '--filter', 'label=com.docker.compose.project='+project).split()
    require(len(ids) == len(services) > 0)
    observed = {}
    ports = []
    for c in json.loads(run('docker', 'inspect', *ids)):
        cfg = c['Config']
        name = cfg['Labels']['com.docker.compose.service']
        require(name in services and name not in observed and c['State']['Status'] == 'running')
        require(c['State'].get('Health', {}).get('Status', 'healthy') == 'healthy')
        revision = sha(cfg['Image'].rsplit(':', 1)[-1])
        require(cfg['Image'] == services[name]+':'+revision and
                cfg['Labels']['com.docker.compose.project'] == project and
                c['Image'] == image(cfg['Image'], revision))
        require(all(e == 'SOURCE_COMMIT='+revision for e in cfg['Env'] if e.startswith('SOURCE_COMMIT=')))
        ports.extend(int(b['HostPort']) for entries in c['HostConfig']['PortBindings'].values() for b in entries)
        observed[name] = (revision, sorted((v['Name'], v['Destination'], v['RW'])
                                          for v in c['Mounts'] if v['Type'] == 'volume'))
    require(set(observed) == set(services) and port in ports)
    versions = {v[0] for v in observed.values()}
    require(len(versions) == 1)
    return versions.pop(), {k:v[1] for k,v in observed.items()}


def ready(services, revision):
    try:
        for tag in services.values():
            image(tag+':'+revision, revision)
        return True
    except (ValueError, KeyError, subprocess.SubprocessError, TypeError):
        return False


def probe(profile):
    for path, code in profile['checks'].items():
        require(path.startswith('/') and not path.startswith('//'))
        conn = http.client.HTTPConnection('127.0.0.1', profile['port'], timeout=3)
        try:
            conn.request('GET', path, headers=profile['headers'])
            require(conn.getresponse().status == code)
        finally:
            conn.close()


def deploy(project, profile, revision, mounts):
    compose = ['docker','compose','-p',project,'--env-file','.env','-f','docker-compose.yaml']
    env = {'PATH':'/usr/bin:/bin','HOME':'/root','OLYMPRA_REVISION':revision}
    def execute(*args, timeout=10):
        return subprocess.run(compose+list(args), env=env, capture_output=True, check=True,
                              timeout=timeout, text=True).stdout
    cfg = json.loads(execute('config','--format','json'))
    require({k:v.get('image') for k,v in cfg['services'].items()} ==
            {k:v+':'+revision for k,v in profile['services'].items()})
    for k, v in cfg['services'].items():
        require(not v.get('privileged') and all(m['type']=='volume' for m in v.get('volumes',[])))
        require(sorted((cfg['volumes'][m['source']]['name'], m['target'], not m.get('read_only',False))
                       for m in v.get('volumes',[])) == mounts[k])
    execute('up','--no-build','--pull','never','-d',timeout=95)
    deadline = time.monotonic()+70
    while True:
        try:
            require(observe(project,profile['services'],profile['port']) == (revision,mounts))
            probe(profile)
            return
        except Exception:
            if time.monotonic() >= deadline:
                raise
            time.sleep(2)


class ChangedInputs(ValueError):
    pass


def source_tree(stream, root):
    size = 0
    prefix = None
    with tarfile.open(fileobj=stream, mode='r|gz') as archive:
        for index, member in enumerate(archive):
            parts = member.name.split('/')
            require(index < 30000 and all(p not in ('', '.', '..') for p in parts))
            prefix = prefix or parts[0]
            require(parts[0] == prefix)
            if member.isdir():
                continue
            size += member.size
            require(len(parts) > 1 and member.isfile() and 0 <= size <= 256 * 1024**2)
            path = root.joinpath(*parts[1:])
            path.parent.mkdir(parents=True, exist_ok=True)
            with path.open('xb') as target:
                shutil.copyfileobj(archive.extractfile(member), target)
            path.chmod(0o755 if member.mode & 0o111 else 0o644)


def layer_digest(root, raw, layer):
    boundary = layer['boundary'].encode()
    if raw.count(boundary) != 1:
        raise ChangedInputs()
    digest = hashlib.sha256(raw.partition(boundary)[0])
    for name in layer['inputs']:
        path = root / name
        for item in sorted(path.rglob('*') if path.is_dir() else root.glob(name)):
            if item.is_file():
                digest.update(json.dumps([str(item.relative_to(root)), item.stat().st_mode,
                                          hashlib.sha256(item.read_bytes()).hexdigest()]).encode())
    return digest.hexdigest()


def recipe(root, spec):
    path = (root / spec.get('dockerfile', 'Dockerfile')).resolve()
    require(path.is_relative_to(root) and path.stat().st_size <= 1024**2)
    raw = path.read_bytes()
    layer = spec.get('reuse')
    if not layer:
        return raw
    if layer_digest(root, raw, layer) != layer['digest']:
        raise ChangedInputs()
    require(image(layer['image'], sha(layer['revision'])) == layer['id'])
    suffix = raw[raw.index(layer['boundary'].encode()):]
    return (f"FROM {layer['image']} AS olympra_seed\nFROM scratch AS {layer['stage']}\n"
            f"COPY --from=olympra_seed {layer['source']} {layer['destination']}\n").encode() + suffix


def build(profile, revision, archive, trial):
    services = profile['services']
    specs = profile.get('builds', {name: {} for name in services})
    require(set(specs) == set(services) and len(set(services.values())) == len(services))
    deadline = time.monotonic() + 285
    with tempfile.TemporaryDirectory(prefix='olympra-build-') as tmp:
        root = Path(tmp)
        source_tree(archive, root)
        recipes = {name: recipe(root, spec) for name, spec in specs.items()}
        built = {}
        for name, spec in specs.items():
            context = (root / spec.get('context', '.')).resolve()
            require(context.is_relative_to(root) and context.is_dir())
            tag = services[name]+':'+revision
            if not trial and ready({name: services[name]}, revision):
                continue
            args = ['docker', 'build', '--quiet', '--file', '-', '--label',
                    'org.opencontainers.image.revision='+revision]
            if spec.get('target'):
                args.extend(['--target', spec['target']])
            remaining = deadline - time.monotonic()
            require(remaining > 0)
            result = subprocess.run(args + [str(context)], input=recipes[name],
                                    env={'PATH':'/usr/bin:/bin', 'HOME':'/root', 'DOCKER_BUILDKIT':'1'},
                                    check=True, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                    timeout=remaining)
            ident = result.stdout.decode().strip()
            require(re.fullmatch('sha256:[0-9a-f]{64}', ident) and image(ident, revision) == ident)
            built[tag] = ident
        if not trial:
            for tag, ident in built.items():
                run('docker', 'tag', ident, tag)
            require(ready(services, revision))
        return len(built)


def main(action, project, revision):
    require(action in ('inspect','apply','build') and re.fullmatch('[a-z0-9]{8,64}',project))
    sha(revision)
    directory = ROOT/project
    for p in (ROOT,directory,directory/'profile.json',directory/'docker-compose.yaml',directory/'.env'):
        require(not p.is_symlink() and p.stat().st_uid == 0 and not p.stat().st_mode & 0o022)
    os.chdir(directory)
    with open('profile.json') as file:
        mode = fcntl.LOCK_SH if action == 'inspect' else fcntl.LOCK_EX
        fcntl.flock(file, mode | fcntl.LOCK_NB)
        profile = json.load(file)
        request = json.loads(sys.stdin.buffer.readline(2048) if action == 'build' else sys.stdin.read(2048))
        for key in ('application','project','port'):
            require(request[key] == profile[key])
        services = profile['services']
        current, mounts = observe(project, services, profile['port'])
        journal = Path('pending.json')
        require(not journal.exists())
        if action == 'build':
            require(current == request['previous'])
            source = sys.stdin.buffer.read(52428801)
            require(0 < len(source) <= 52428800)
            count = build(profile, revision, io.BytesIO(source), current == revision)
            require(observe(project, services, profile['port']) == (current, mounts))
            return {'commit': current, 'ready': True, 'built': count}
        if action == 'apply' and current != revision:
            require(current == request['previous'] and ready(services,revision))
            probe(profile)
            with journal.open('x') as pending:
                json.dump({'previous':current,'target':revision},pending)
                pending.flush()
                os.fsync(pending.fileno())
            try:
                deploy(project,profile,revision,mounts)
            except Exception:
                deploy(project,profile,current,mounts)
                journal.unlink()
                raise
            journal.unlink()
            current = revision
        return {'commit': current, 'ready': current == revision or ready(services,revision)}


if __name__ == '__main__':
    try:
        print(json.dumps(main(*sys.argv[1:])))
    except ChangedInputs:
        print(json.dumps({'error':'inputs'}))
        sys.exit(1)
    except Exception:
        sys.exit(1)
