#!/usr/bin/env python3
"""Forced SSH command: write only bounded Olympra file-provider routes."""
import contextlib
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import sys
import tempfile

@contextlib.contextmanager
def locked(path):
    with open(path, 'a+b') as stream:
        if os.name == 'nt':
            import msvcrt
            stream.seek(0)
            if stream.read(1) == b'':
                stream.write(b'0'); stream.flush()
            stream.seek(0); msvcrt.locking(stream.fileno(), msvcrt.LK_LOCK, 1)
        else:
            import fcntl
            fcntl.flock(stream, fcntl.LOCK_EX)
        try:
            yield
        finally:
            if os.name == 'nt':
                stream.seek(0); msvcrt.locking(stream.fileno(), msvcrt.LK_UNLCK, 1)
            else:
                fcntl.flock(stream, fcntl.LOCK_UN)

def require(condition):
    if not condition:
        raise ValueError('Routingopdracht afgewezen; controleer domein, netwerk, versie en bestandseigendom.')

def atomic(path, content, mode):
    require(not path.is_symlink())
    temporary = None
    try:
        descriptor, temporary = tempfile.mkstemp(prefix='.olympra-', dir=path.parent)
        with os.fdopen(descriptor, 'wb') as stream:
            os.chmod(temporary, mode)
            stream.write(content); stream.flush(); os.fsync(stream.fileno())
        os.replace(temporary, path)
        if os.name != 'nt':
            directory = os.open(path.parent, os.O_DIRECTORY)
            try:
                os.fsync(directory)
            finally:
                os.close(directory)
    finally:
        if temporary and os.path.exists(temporary):
            os.unlink(temporary)

def handle(payload, config):
    require(isinstance(payload, dict) and payload.get('action') in ('ping', 'apply', 'withdraw'))
    base = config['baseDomain']
    entrypoint = config['entryPoint']
    dynamic = Path(config['directory'])
    state = Path(config['stateDirectory'])
    require(dynamic.is_dir() and state.is_dir() and dynamic.resolve() == dynamic.absolute() and state.resolve() == state.absolute())
    if payload['action'] == 'ping':
        return {'ok': True, 'protocol': 1, 'baseDomain': base, 'entryPoint': entrypoint, 'internalEntryPoint': config['internalEntryPoint']}
    require(set(payload) == {'action', 'stack', 'sequence', 'domain', 'host', 'port', 'exposure'})
    stack = payload['stack']
    require(isinstance(stack, str) and re.fullmatch(r'[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}', stack))
    require(isinstance(payload['sequence'], int) and not isinstance(payload['sequence'], bool) and 1 <= payload['sequence'] <= 2147483647)
    domain = payload['domain']
    require(isinstance(domain, str) and len(domain) <= 253 and re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.' + re.escape(base), domain))
    require(isinstance(payload['port'], int) and not isinstance(payload['port'], bool) and 20000 <= payload['port'] <= 40000)
    address = ipaddress.ip_address(payload['host'])
    require(address.version == 4 and not address.is_loopback and not address.is_link_local and not address.is_multicast
            and any(address in ipaddress.ip_network(network) for network in config['allowedBackends']))
    require(payload['exposure'] in ('internal', 'external'))
    entrypoint = config['internalEntryPoint'] if payload['exposure'] == 'internal' else entrypoint
    name = 'olympra-' + stack
    document = {'http': {'routers': {name: {'rule': 'Host(`' + domain + '`)', 'entryPoints': [entrypoint], 'service': name}},
                         'services': {name: {'loadBalancer': {'passHostHeader': True, 'servers': [{'url': 'http://' + str(address) + ':' + str(payload['port'])}]}}}}}
    if payload['action'] == 'withdraw' or (config.get('externalOnly') and payload['exposure'] == 'internal'):
        document = {'http': {}}
    content = (json.dumps(document, sort_keys=True, separators=(',', ':')) + '\n').encode()
    checksum = hashlib.sha256(content).hexdigest()
    route = dynamic / (name + '.yml')
    metadata = state / (stack + '.json')
    with locked(state / 'routing.lock'):
        require(not route.is_symlink() and not metadata.is_symlink())
        previous = json.loads(metadata.read_text()) if metadata.exists() else None
        current = hashlib.sha256(route.read_bytes()).hexdigest() if route.exists() else None
        record = {'sequence': payload['sequence'], 'checksum': checksum}
        if previous:
            require(payload['sequence'] >= previous['sequence'])
            if payload['sequence'] == previous['sequence']:
                require(previous['checksum'] == checksum)
            if current is not None:
                require(current in (previous['checksum'], checksum))
        else:
            require(current is None)
            # Establish ownership before publishing a route for the first time.
            atomic(metadata, json.dumps(record).encode(), 0o600)
        # An empty HTTP section invalidates the entire Traefik file provider.
        if not document['http']:
            route.unlink(missing_ok=True)
        elif current != checksum:
            atomic(route, content, 0o644)
        if previous and previous != record:
            atomic(metadata, json.dumps(record).encode(), 0o600)
    return {'ok': True, 'stack': stack, 'sequence': payload['sequence'], 'domain': domain, 'exposure': payload['exposure'], 'host': str(address), 'port': payload['port'], 'checksum': checksum}

if __name__ == '__main__':
    try:
        content = sys.stdin.buffer.read(16385)
        require(len(content) <= 16384)
        config = json.loads(Path('/etc/olympra-routing.json').read_text())
        print(json.dumps(handle(json.loads(content), config)))
    except Exception:
        print(json.dumps({'ok': False, 'error': 'Routingopdracht niet bevestigd. Controleer de lokale configuratie; geen ruwe details.'}))
        sys.exit(1)
