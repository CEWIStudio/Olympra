#!/usr/bin/python3 -I
"""Only run administrator-installed Compose profiles, never repository commands."""
import fcntl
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


def main(action, project, revision):
    require(action in ('inspect','apply') and re.fullmatch('[a-z0-9]{8,64}',project))
    sha(revision)
    directory = ROOT/project
    for p in (ROOT,directory,directory/'profile.json',directory/'docker-compose.yaml',directory/'.env'):
        require(not p.is_symlink() and p.stat().st_uid == 0 and not p.stat().st_mode & 0o022)
    os.chdir(directory)
    with open('profile.json') as file:
        mode = fcntl.LOCK_SH if action == 'inspect' else fcntl.LOCK_EX
        fcntl.flock(file, mode | fcntl.LOCK_NB)
        profile = json.load(file)
        request = json.loads(sys.stdin.read(2048))
        for key in ('application','project','port'):
            require(request[key] == profile[key])
        services = profile['services']
        current, mounts = observe(project, services, profile['port'])
        journal = Path('pending.json')
        require(not journal.exists())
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
    except Exception:
        sys.exit(1)
