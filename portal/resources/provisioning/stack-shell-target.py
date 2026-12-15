"""Read-only preflight on the deployment VM. Never accept terminal input here."""
import json
import re
import subprocess
import sys


def docker(*args):
    return subprocess.check_output(['docker', *args], timeout=6, stderr=subprocess.DEVNULL)


def target(container, uuid, service):
    labels = container['Config'].get('Labels') or {}
    if not (container['State']['Running'] and labels.get('coolify.managed') == 'true'
            and labels.get('com.docker.compose.service') == service
            and labels.get('com.docker.compose.project') == uuid
            and (labels.get('coolify.serviceUuid') == uuid or labels.get('coolify.applicationUuid') == uuid)):
        return False
    host = container['HostConfig']
    if (host['Privileged'] or host['PidMode'] or host['UTSMode'] or host['IpcMode'] not in ('private', 'none')
            or host['CgroupnsMode'] != 'private' or host['Runtime'] != 'runc'
            or any(host.get(k) for k in ('CapAdd', 'Devices', 'DeviceRequests', 'DeviceCgroupRules', 'VolumesFrom'))
            or any(opt not in ('no-new-privileges', 'no-new-privileges:true') for opt in host['SecurityOpt'] or [])):
        return False
    networks = container['NetworkSettings']['Networks']
    if uuid not in networks:
        return False
    for name in networks:
        if name != uuid and not name.startswith(uuid + '_'):
            return False
        network = json.loads(docker('network', 'inspect', name))[0]
        if network['Driver'] != 'bridge':
            return False
        if name != uuid and (network.get('Labels') or {}).get('com.docker.compose.project') != uuid:
            return False
    for mount in container['Mounts']:
        if mount['Type'] != 'volume' or mount['Driver'] != 'local':
            return False
        if not mount['Name'].startswith(uuid + '_'):
            # Docker image VOLUME declarations may create private anonymous volumes.
            if not re.fullmatch('[a-f0-9]{64}', mount['Name']):
                return False
            owners = docker('ps', '-aq', '--no-trunc', '--filter', 'volume='+mount['Name']).decode().splitlines()
            if owners != [container['Id']]:
                return False
        volume = json.loads(docker('volume', 'inspect', mount['Name']))[0]
        if volume['Options'] or volume['Driver'] != 'local':
            return False
    return True


def resolve_target(uuid, service):
    ids = docker('ps', '-q', '--no-trunc', '--filter', 'label=com.docker.compose.project='+uuid,
                 '--filter', 'label=com.docker.compose.service='+service).decode().splitlines()
    if len(ids) != 1 or not re.fullmatch('[a-f0-9]{64}', ids[0]):
        sys.exit(1)
    container = json.loads(docker('inspect', ids[0]))[0]
    if not target(container, uuid, service):
        sys.exit(1)
    return container


if __name__ == '__main__' and len(sys.argv) == 3:
    print(resolve_target(*sys.argv[1:])['Id'])
