import base64
import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

ROUTE_ROOT = Path('/srv/olympra-traefik')


def command(*args, timeout=8):
    return subprocess.check_output(args, text=True, timeout=timeout)


def require(condition):
    if not condition:
        raise ValueError('Traefik-configuratie wordt niet ondersteund of wijkt af.')


def replace(path, text, mode):
    require(not path.is_symlink())
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as handle:
        temporary = Path(handle.name)
    try:
        temporary.write_bytes(text)
        temporary.chmod(mode)
        temporary.replace(path)
    finally:
        temporary.unlink(missing_ok=True)


def running_traefik():
    containers = command('docker', 'ps', '--filter', 'label=com.docker.compose.service=traefik', '-q').splitlines()
    require(len(containers) == 1)
    traefik = json.loads(command('docker', 'inspect', containers[0]))[0]
    require(re.fullmatch(r'(?:docker\.io/)?(?:library/)?traefik(?::[^/]+|@sha256:[a-f0-9]{64})?', traefik['Config']['Image']))
    return traefik


def discover(traefik, port):
    args = traefik['Args']
    flags = [arg.lower() for arg in args]
    entrypoints = [match[1] for arg in args
                   if (match := re.fullmatch(r'--entrypoints\.([a-zA-Z][a-zA-Z0-9_-]{0,39})\.address=:' + str(port), arg, re.I))]
    require(len(entrypoints) == 1 and not any(flag.startswith(('--configfile', '--entrypoints.' + entrypoints[0].lower() + '.http.redirections.')) for flag in flags)
            and not any(value.upper().startswith(('TRAEFIK_PROVIDERS_FILE', 'TRAEFIK_CONFIGFILE')) for value in traefik['Config'].get('Env', [])))
    directories = [arg.split('=', 1)[1] for arg in args if arg.lower().startswith('--providers.file.directory=')]
    if not any(flag.startswith('--providers.file') for flag in flags):
        return entrypoints[0], None
    require(len(directories) == 1
            and not any(flag.startswith('--providers.file.filename') for flag in flags)
            and all(flag == '--providers.file.watch=true' for flag in flags if flag.startswith('--providers.file.watch')))
    sources = [Path(mount['Source']) for mount in traefik['Mounts'] if mount.get('Type') == 'bind'
               and mount['Destination'] == directories[0]]
    require(len(sources) == 1)
    directory = sources[0]
    require(secure_path(directory) and directory.is_dir()
            and any(root in directory.parents for root in map(Path, ('/opt', '/srv', '/etc/traefik'))))
    return entrypoints[0], directory


def secure_path(path):
    return (re.fullmatch(r'/[A-Za-z0-9._/-]+', str(path)) and path.resolve() == path
            and all(item.stat().st_uid == 0 and not item.stat().st_mode & 0o022
                    for item in (path, *path.parents) if item.exists()))


def attach_directory(traefik, entrypoint, port):
    labels = traefik['Config']['Labels']
    project = labels['com.docker.compose.project']
    workdir = Path(labels['com.docker.compose.project.working_dir'])
    files = [Path(file) for file in labels['com.docker.compose.project.config_files'].split(',')]
    require(re.fullmatch(r'[a-z0-9][a-z0-9_-]*', project) and workdir.is_dir() and secure_path(workdir)
            and all(file.is_file() and secure_path(file) for file in files))
    default_overrides = {'compose.yaml': 'compose.override.yaml', 'compose.yml': 'compose.override.yaml',
                         'docker-compose.yaml': 'docker-compose.override.yml', 'docker-compose.yml': 'docker-compose.override.yml'}
    default_name = default_overrides.get(files[0].name) if files == [workdir / files[0].name] else None
    if any((workdir / name).exists() or (workdir / name).is_symlink()
           for name in ('compose.override.yaml', 'compose.override.yml', 'docker-compose.override.yaml', 'docker-compose.override.yml')):
        default_name = None
    override = workdir / (default_name or 'olympra-traefik.override.yaml')
    require(not override.exists() and not override.is_symlink())
    directory = ROUTE_ROOT / project
    mount = '/etc/traefik/olympra-dynamic'
    require(secure_path(directory)
            and not any(mount == existing['Destination'] or mount.startswith(existing['Destination'].rstrip('/') + '/')
                        or existing['Destination'].startswith(mount + '/') for existing in traefik['Mounts']))
    compose = ['docker', 'compose', '--project-directory', str(workdir), '-p', project]
    for file in files:
        compose.extend(['-f', str(file)])
    require(command(*compose, 'config', '--hash', 'traefik').split() == ['traefik', labels['com.docker.compose.config-hash']])
    model = json.loads(command(*compose, 'config', '--format', 'json'))
    service = model['services']['traefik']
    require(service.get('command') == traefik['Args'] and not service.get('build') and not service.get('entrypoint'))
    require(not any(item['Destination'].rstrip('/') == '/etc/traefik'
                    or item['Destination'].startswith('/etc/traefik/traefik.') for item in traefik['Mounts']))
    volume = {'type': 'bind', 'source': str(directory), 'target': mount, 'read_only': True}
    updated = {'services': {'traefik': {
        'command': [arg.replace('$', '$$') for arg in service['command']]
        + [f'--providers.file.directory={mount}', '--providers.file.watch=true'],
        'volumes': [volume],
    }}}
    directory.mkdir(mode=0o755, parents=True, exist_ok=True)
    replace(override, json.dumps(updated, indent=2).encode(), 0o600)
    amended = [*compose, '-f', str(override)]
    up = ['up', '-d', '--no-deps', '--no-build', '--pull', 'never', '--wait', '--wait-timeout', '10', 'traefik']
    try:
        actual = json.loads(command(*amended, 'config', '--format', 'json'))
        actual_service = actual['services']['traefik']
        added_volume = next(item for item in actual_service['volumes'] if item['target'] == mount)
        require(all(added_volume.get(key) == value for key, value in volume.items()))
        expected = dict(service, command=[*service['command'], *updated['services']['traefik']['command'][-2:]],
                        volumes=service.get('volumes', []))
        require(dict(actual_service, volumes=[item for item in actual_service['volumes'] if item['target'] != mount]) == expected)
    except (ValueError, KeyError, StopIteration, subprocess.SubprocessError):
        override.unlink()
        raise
    try:
        command(*amended, *up, timeout=18)
        require(discover(running_traefik(), port) == (entrypoint, directory))
    except (ValueError, KeyError, subprocess.SubprocessError):
        override.unlink()
        command(*compose, *up, timeout=18)
        raise
    return directory, str(override), bool(default_name)


def install(options):
    require(os.geteuid() == 0)
    hub = str(ipaddress.IPv4Address(options['hub']))
    backends = [str(ipaddress.IPv4Address(value)) + '/32' for value in options['backends']]
    require(backends and len(backends) <= 100)
    base = options['baseDomain']
    require(re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}', base))
    key = ' '.join(options['key'].split()[:2])
    require(re.fullmatch(r'ssh-ed25519 [A-Za-z0-9+/]{40,200}={0,3}', key))
    port = int(options['traefikPort'])
    traefik = running_traefik()
    entrypoint, directory = discover(traefik, port)
    require(options['expectedEntryPoint'] in (None, entrypoint))
    state = Path('/var/lib/olympra-edge-routes')
    conf = Path('/etc/olympra-routing.json')
    home = Path('/var/lib/olympra-routing')
    names = json.loads(command('ip', '-j', '-4', 'address'))
    require(any(addr.get('local') == options['edgeHost'] for link in names for addr in link.get('addr_info', [])))
    require(not conf.is_symlink())
    account_exists = subprocess.run(['id', 'olympra-routing'], stdout=subprocess.DEVNULL,
                                    stderr=subprocess.DEVNULL).returncode == 0
    if conf.exists():
        existing = json.loads(conf.read_text())
        require(directory and existing.get('managedBy') == 'olympra-site')
    elif account_exists:
        raise ValueError('Een andere Olympra-routehelper gebruikt dit account.')
    override = None
    auto_load = False
    if directory is None:
        require(options.get('createDirectory'))
        directory, override, auto_load = attach_directory(traefik, entrypoint, port)
    config = {'baseDomain': base, 'entryPoint': entrypoint, 'internalEntryPoint': 'olympra-internal',
              'externalOnly': True, 'allowedBackends': backends, 'directory': str(directory),
              'stateDirectory': str(state), 'managedBy': 'olympra-site'}
    if conf.exists():
        require(all(existing.get(key) == value for key, value in config.items() if key != 'allowedBackends'))
        override = existing.get('composeOverride')
        auto_load = existing.get('composeOverrideAutoLoad', False)
    if override:
        config.update(composeOverride=override, composeOverrideAutoLoad=auto_load)
    for path, mode in [(state, '0700'), (home, '0755'), (home / '.ssh', '0755'), (Path('/usr/local/libexec'), '0755')]:
        require(not path.is_symlink())
        command('install', '-d', '-o', 'root', '-g', 'root', '-m', mode, str(path))
    replace(conf, json.dumps(config).encode(), 0o644)
    if not account_exists:
        command('useradd', '--system', '--user-group', '--home-dir', str(home), '--shell', '/bin/sh', 'olympra-routing')
    replace(Path('/usr/local/libexec/olympra-routing'), base64.b64decode(options['helper'], validate=True), 0o755)
    replace(Path('/usr/local/libexec/olympra-routing-client'), base64.b64decode(options['client'], validate=True), 0o755)
    replace(home / '.ssh/authorized_keys',
            f'from="{hub}",restrict,command="/usr/local/libexec/olympra-routing-client" {key}\n'.encode(), 0o644)
    replace(Path('/etc/systemd/system/olympra-route-apply.socket'), b"""[Unit]
Description=Olympra route publishing socket
[Socket]
ListenStream=/run/olympra-route-apply.sock
SocketGroup=olympra-routing
SocketMode=0660
Accept=yes
[Install]
WantedBy=sockets.target
""", 0o644)
    replace(Path('/etc/systemd/system/olympra-route-apply@.service'), f"""[Unit]
Description=Publish an Olympra route
[Service]
ExecStart=/usr/local/libexec/olympra-routing
StandardInput=socket
StandardOutput=socket
ProtectSystem=strict
ReadWritePaths={directory} {state}
ProtectHome=true
PrivateTmp=true
NoNewPrivileges=true
CapabilityBoundingSet=
RestrictAddressFamilies=AF_UNIX
RuntimeMaxSec=15
""".encode(), 0o644)
    command('systemctl', 'daemon-reload')
    command('systemctl', 'enable', '--now', 'olympra-route-apply.socket')
    print(json.dumps({'entryPoint': entrypoint, 'internalEntryPoint': config['internalEntryPoint'],
                      'composeOverride': override, 'composeOverrideAutoLoad': auto_load}))


if __name__ == '__main__':
    install(EDGE_OPTIONS)
