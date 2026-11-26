#!/usr/bin/python3
"""Forced SSH command for the unprivileged, rootless Docker deployment account."""
import base64
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time

os.umask(0o077)
os.environ['DOCKER_HOST'] = f'unix:///run/user/{os.getuid()}/docker.sock'
def configured_root(metadata=Path('/etc/olympra/guest-paths.json')):
    if not metadata.exists() and not metadata.is_symlink():
        return Path.home() / 'olympra-apps'
    if metadata.is_symlink() or not metadata.is_file() or metadata.stat().st_uid != 0 or metadata.stat().st_mode & 0o022 or metadata.stat().st_size > 4096:
        raise ValueError('Untrusted guest paths metadata')
    data = json.loads(metadata.read_text())
    root = data.get('root', '')
    if not isinstance(root, str) or not re.fullmatch(r'/srv/[a-z][a-z0-9_-]{0,47}', root) or data.get('apps') != root + '/apps':
        raise ValueError('Invalid guest paths metadata')
    if Path(root).resolve() != Path(root) or Path(data['apps']).resolve() != Path(data['apps']):
        raise ValueError('Symlink refused in application path')
    return Path(data['apps'])


ROOT = configured_root()


def command(args, timeout=60):
    result = subprocess.run(args, capture_output=True, text=True, timeout=timeout, check=False)
    if result.returncode:
        # Build output can contain application secrets. Never forward raw output to the portal.
        raise RuntimeError(f'Command {args[0]} failed with exit code {result.returncode}')
    if len(result.stdout) > 1500000:
        raise RuntimeError('Command output exceeds inventory limit')
    return result.stdout


def system_docker_inventory(path=Path('/run/olympra-docker-inventory/inventory.json')):
    try:
        if path.is_symlink() or not path.is_file():
            return None
        info = path.stat()
        if info.st_uid != 0 or info.st_mode & 0o022 or info.st_size > 500_000:
            return None
        data = json.loads(path.read_text(encoding='utf-8'))
        if isinstance(data, dict) and isinstance(data.get('observedAt'), str) and isinstance(data.get('containers'), list):
            return data
    except (OSError, ValueError):
        return None
    return None


def inventory():
    container_format = '{"Names":{{json .Names}},"Image":{{json .Image}},"Status":{{json .Status}},"Ports":{{json .Ports}}}'
    try:
        containers = [json.loads(line) for line in command(['docker', 'ps', '-a', '--no-trunc', '--format', container_format]).splitlines()]
    except (OSError, RuntimeError, ValueError, subprocess.TimeoutExpired):
        containers = None
    packages = []
    if Path('/usr/bin/dpkg-query').exists():
        packages = [line.split('\t', 1) for line in command(['dpkg-query', '-W', '-f=${binary:Package}\t${Version}\n']).splitlines()]
    services = json.loads(command(['systemctl', 'list-units', '--type=service', '--all', '--output=json', '--no-pager']))
    result = {'observedAt': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()), 'containers': containers, 'packages': packages, 'services': services}
    docker = system_docker_inventory()
    if docker is not None:
        result['systemDocker'] = docker
    return result


def extract_archive(encoded, destination):
    archive = base64.b64decode(encoded, validate=True)
    if len(archive) > 50 * 1024 * 1024:
        raise ValueError('Archive too large')
    with tarfile.open(fileobj=io.BytesIO(archive), mode='r:gz') as tar:
        members = []
        expanded = 0
        for member in tar:
            expanded += member.size
            if len(members) >= 10000 or expanded > 200 * 1024 * 1024:
                raise ValueError('Expanded archive too large')
            members.append(member)
        for member in members:
            parts = PurePosixPath(member.name).parts
            if not parts or PurePosixPath(member.name).is_absolute() or '\\' in member.name or '..' in parts or not (member.isfile() or member.isdir()):
                raise ValueError('Unsafe archive member')
            # GitLab wraps the archive in one project directory; strip exactly that level.
            relative = parts[1:]
            if not relative:
                continue
            target = destination.joinpath(*relative)
            target.parent.mkdir(parents=True, exist_ok=True)
            if member.isdir():
                target.mkdir(exist_ok=True)
            else:
                if target.exists():
                    raise ValueError('Duplicate archive member')
                with tar.extractfile(member) as source, target.open('xb') as output:
                    while chunk := source.read(65536):
                        output.write(chunk)
                # The extraction root is private. Preserve readability for the image's runtime user.
                target.chmod(0o755 if member.mode & 0o111 else 0o644)


def build_image(data, namespace='olympra-build'):
    app = data.get('app', '')
    sha = data.get('sha', '')
    if not re.fullmatch(r'[a-z][a-z0-9-]{0,39}', app) or not re.fullmatch(r'[a-f0-9]{40}', sha):
        raise ValueError('Invalid app or SHA')
    context = data.get('context', '.')
    if not isinstance(context, str) or not re.fullmatch(r'(?:\./)?[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*', context) or '..' in context.split('/'):
        raise ValueError('Build context must be inside the repository')
    ROOT.mkdir(exist_ok=True)
    image = f'{namespace}/{app}:{sha}'
    with tempfile.TemporaryDirectory(prefix='build-', dir=ROOT) as release:
        release = Path(release)
        extract_archive(data['archive'], release)
        build_context = release / context
        if not (build_context / 'Dockerfile').is_file():
            raise ValueError('Build context must contain a Dockerfile')
        command(['docker', 'build', '--pull', '--label', f'olympra.commit={sha}', '--label',
                 f'org.opencontainers.image.revision={sha}', '-t', image, str(build_context)], timeout=600)
    image_id = command(['docker', 'image', 'inspect', '--format', '{{.Id}}', image]).strip()
    if not re.fullmatch(r'sha256:[a-f0-9]{64}', image_id):
        raise RuntimeError('Docker image identity could not be verified')
    result = {'sha': sha, 'image': image, 'imageId': image_id}
    if 'releaseId' in data:
        result.update(save_release_image(data['releaseId'], image_id))
    return result


def release_archive(release_id):
    if not isinstance(release_id, str) or not re.fullmatch(r'[a-f0-9-]{36}', release_id):
        raise ValueError('Invalid image transfer ID')
    path = ROOT / ('image-' + release_id + '.tar')
    if path.is_symlink():
        raise ValueError('Invalid image archive path')
    return path


def save_release_image(release_id, image_id):
    archive = release_archive(release_id)
    count = 0
    checksum = hashlib.sha256()
    with archive.open('xb') as stream:
        try:
            with subprocess.Popen(['docker', 'image', 'save', image_id], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as process:
                try:
                    while chunk := process.stdout.read(1048576):
                        count += len(chunk)
                        if count > 4 * 1024**3:
                            raise ValueError('Image archive is too large')
                        checksum.update(chunk)
                        stream.write(chunk)
                    if process.wait(timeout=30) != 0 or not count:
                        raise RuntimeError('Image archive could not be exported')
                finally:
                    if process.poll() is None:
                        process.kill()
        except BaseException:
            archive.unlink()
            raise
    return {'bytes': count, 'sha256': checksum.hexdigest()}


def deploy(data):
    app = data.get('app', '')
    sha = data.get('sha', '')
    port = data.get('port')
    container_port = data.get('containerPort')
    if not isinstance(port, int) or not 20000 <= port <= 40000 or not isinstance(container_port, int) or not 1 <= container_port <= 65535:
        raise ValueError('Invalid port')
    image = build_image({**data, 'context': '.'}, namespace='olympra')['image']
    name = f'olympra-{app}'
    old = command(['docker', 'ps', '-a', '--filter', f'name=^/{name}$', '--format', '{{.ID}}']).strip()
    if old:
        command(['docker', 'rm', '-f', name])
    command(['docker', 'run', '-d', '--name', name, '--restart', 'unless-stopped', '--memory', '512m', '--cpus', '1', '--pids-limit', '256', '--security-opt', 'no-new-privileges', '--cap-drop', 'ALL', '-p', f'{port}:{container_port}', '--label', f'olympra.commit={sha}', image], timeout=120)
    time.sleep(3)
    state = json.loads(command(['docker', 'inspect', '--format', '{{json .State}}', name]))
    if not state.get('Running') or state.get('Health', {}).get('Status') == 'unhealthy':
        raise RuntimeError('Container did not remain running')
    return {'sha': sha, 'container': name, 'port': port, 'status': 'running', 'health': state.get('Health', {}).get('Status', 'not-defined')}


def main():
    data = json.loads(sys.stdin.buffer.read(72 * 1024 * 1024 + 1))
    if data.get('action') == 'inventory':
        result = inventory()
    elif data.get('action') == 'deploy':
        result = deploy(data)
    elif data.get('action') == 'build-image':
        result = build_image(data)
    elif data.get('action') == 'read-release-image':
        path = release_archive(data.get('releaseId'))
        if not path.is_file() or path.stat().st_size > 4 * 1024**3:
            raise ValueError('Invalid image archive')
        with path.open('rb') as stream:
            shutil.copyfileobj(stream, sys.stdout.buffer, 1048576)
        return
    elif data.get('action') == 'cleanup-release-image':
        release_archive(data.get('releaseId')).unlink(missing_ok=True)
        result = {'ok': True}
    else:
        raise ValueError('Unsupported action')
    print(json.dumps(result))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps({'error': str(error)[:300]}))
        sys.exit(1)
