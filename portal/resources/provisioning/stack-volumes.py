#!/usr/bin/env python3
"""Cold-copy only Coolify-owned local named volumes. Invoked by technical automation."""
import hashlib
import io
import json
import os
import pathlib
import re
import shutil
import subprocess
import sys
import tarfile

ROOT = pathlib.Path('/var/lib/olympra-stack-moves')
LIMIT = 4 * 1024 ** 3


class BoundedWriter:
    def __init__(self, stream):
        self.stream = stream
        self.count = 0

    def write(self, data):
        require(self.count + len(data) <= LIMIT, 'Archive exceeds transfer limit')
        self.count += len(data)
        return self.stream.write(data)


def require(condition, message):
    if not condition:
        raise ValueError(message)


def identifier(value):
    require(isinstance(value, str) and re.fullmatch(r'[A-Za-z0-9_-]{1,100}', value), 'Invalid identifier')
    return value


def docker(*args):
    result = subprocess.run(['docker', *args], check=True, capture_output=True, timeout=60)
    require(len(result.stdout) < 2 * 1024 ** 2, 'Docker response too large')
    return result.stdout.decode().strip()


def workspace(move):
    identifier(move)
    ROOT.mkdir(mode=0o700, parents=True, exist_ok=True)
    require(not ROOT.is_symlink(), 'Unsafe work directory')
    directory = ROOT / move
    directory.mkdir(mode=0o700, exist_ok=True)
    require(not directory.is_symlink(), 'Unsafe work directory')
    return directory


def volume_suffix(name, app):
    if name.startswith(app+'_') and re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,80}', name[len(app)+1:]):
        return name[len(app)+1:], '_'
    if name.startswith(app+'-') and re.fullmatch(r'olympra-[a-f0-9]{32}-agentos', name[len(app)+1:]):
        return name[len(app)+1:], '-'
    return None


def volume(name, app):
    identifier(app)
    require(volume_suffix(name, app) is not None, 'Foreign volume refused')
    data = json.loads(docker('volume', 'inspect', name))[0]
    require(data.get('Name') == name and data.get('Driver') == 'local' and not data.get('Options'), 'Only plain local named volumes supported')
    mount = pathlib.Path(data['Mountpoint'])
    require(mount.is_dir() and not mount.is_symlink(), 'Unsafe volume mount')
    return mount


def containers():
    ids = docker('ps', '-aq').splitlines()
    require(len(ids) <= 2000, 'Too many containers')
    return json.loads(docker('inspect', *ids)) if ids else []


def belongs_to_stack(container, app):
    labels = container.get('Config', {}).get('Labels') or {}
    return labels.get('coolify.applicationUuid') == app or (
        labels.get('com.docker.compose.project') == app and 'coolify.applicationId' in labels
    )


def images(app):
    identifier(app)
    images_by_id = {}
    rows = []
    for container in containers():
        config = container['Config']
        labels = config.get('Labels') or {}
        coolify_service = labels.get('coolify.managed') == 'true' and labels.get('coolify.serviceUuid') == app \
            and labels.get('com.docker.compose.project') == app
        if not container.get('State', {}).get('Running') or not (belongs_to_stack(container, app) or coolify_service):
            continue
        image_id = container['Image']
        if image_id not in images_by_id:
            metadata = json.loads(docker('image', 'inspect', image_id))[0]
            revision = (metadata.get('Config', {}).get('Labels') or {}).get('org.opencontainers.image.revision')
            images_by_id[image_id] = {
                'repoDigests': metadata.get('RepoDigests') or [],
                'revision': revision if isinstance(revision, str) and re.fullmatch(r'[a-f0-9]{40}', revision) else None,
            }
        rows.append({'service': labels.get('com.docker.compose.service', 'app'),
                     'reference': config['Image'], 'imageId': image_id, **images_by_id[image_id]})
    return {'images': rows}


def release_image(app, service, revision):
    identifier(app)
    identifier(service)
    require(re.fullmatch(r'[a-f0-9]{40}', revision), 'Invalid release revision')
    candidates = [row for row in images(app)['images'] if row['service'] == service]
    require(candidates and all(row['revision'] == revision for row in candidates), 'Running revision does not match')
    image_ids = {row['imageId'] for row in candidates}
    require(len(image_ids) == 1, 'Running replicas use different images')
    image_id = image_ids.pop()
    require(re.fullmatch(r'sha256:[a-f0-9]{64}', image_id), 'Invalid image ID')
    return {'revision': revision, 'imageId': image_id, 'references': sorted({row['reference'] for row in candidates})}


def export_release_image(app, service, revision, move):
    release = release_image(app, service, revision)
    target = workspace(move) / 'image.tar'
    with target.open('xb') as output:
        os.fchmod(output.fileno(), 0o600)
        writer = BoundedWriter(output)
        with subprocess.Popen(['docker', 'image', 'save', release['imageId']], stdout=subprocess.PIPE) as process:
            try:
                shutil.copyfileobj(process.stdout, writer, 1048576)
                require(process.wait() == 0, 'Image export failed')
            finally:
                if process.poll() is None:
                    process.kill()
    return {**release, 'bytes': target.stat().st_size, 'sha256': checksum(target)}


def restore_release_image(move, target_app, revision, image_digest):
    identifier(target_app)
    require(re.fullmatch(r'[a-f0-9]{40}', revision) and re.fullmatch(r'[a-f0-9]{64}', image_digest), 'Invalid release identity')
    source = workspace(move) / 'image.tar'
    image_id = 'sha256:' + image_digest
    require(source.is_file() and not source.is_symlink() and source.stat().st_size <= LIMIT, 'Invalid image archive')
    with tarfile.open(source, 'r:') as archive:
        def read_json(name):
            entry = archive.getmember(name)
            require(entry.isfile() and entry.size <= 1048576, 'Invalid image manifest')
            with archive.extractfile(entry) as stream:
                return json.load(stream)

        entries = archive.getmembers()
        require(len(entries) <= 1000 and len({entry.name for entry in entries}) == len(entries), 'Invalid image archive entries')
        for entry in entries:
            require((entry.isfile() and (entry.name in {'manifest.json', 'index.json', 'oci-layout'}
                                         or re.fullmatch(r'blobs/sha256/[a-f0-9]{64}', entry.name)))
                    or (entry.isdir() and entry.name in {'blobs', 'blobs/sha256'}), 'Unexpected image archive entry')
        manifest = read_json('manifest.json')
        require(isinstance(manifest, list) and len(manifest) == 1 and not manifest[0].get('RepoTags'), 'Image must be untagged')
        index = read_json('index.json')['manifests']
        image_entries = [entry for entry in index if entry.get('digest') == image_id and not entry.get('annotations')]
        require(len(image_entries) == 1, 'Image index does not match tested image')
        for entry in index:
            if entry == image_entries[0]:
                continue
            annotations = entry.get('annotations') or {}
            require(entry.get('artifactType') == 'application/vnd.docker.attestation.manifest.v1+json'
                    and set(annotations) == {'io.containerd.manifest.subject'}
                    and re.fullmatch(r'sha256:[a-f0-9]{64}', annotations['io.containerd.manifest.subject']),
                    'Unexpected image index entry')
    docker('image', 'load', '--input', str(source))
    metadata = json.loads(docker('image', 'inspect', image_id))[0]
    require(metadata.get('Id') == image_id and (metadata.get('Config', {}).get('Labels') or {}).get('org.opencontainers.image.revision') == revision,
            'Imported image does not match tested release')
    tag = f'olympra-release/{target_app.lower()}:{revision}-{image_digest[:12]}'
    docker('image', 'tag', image_id, tag)
    return {'ok': True, 'image': tag, 'imageId': image_id, 'revision': revision}


def inspect(app):
    identifier(app)
    names = [name for name in docker('volume', 'ls', '--format', '{{.Name}}').splitlines() if volume_suffix(name, app) is not None]
    require(len(names) <= 20, 'Too many volumes')
    running = 0
    for container in containers():
        if belongs_to_stack(container, app):
            running += 1 if container.get('State', {}).get('Running') else 0
            for mount in container.get('Mounts', []):
                require(mount.get('Type') == 'volume' and mount.get('Name') in names, 'Bind or anonymous mounts require a separate migration plan')
    result = []
    for name in names:
        mount = volume(name, app)
        size = int(subprocess.check_output(['du', '-sb', str(mount)], timeout=60).decode().split()[0])
        suffix, separator = volume_suffix(name, app)
        result.append({'name': name, 'suffix': suffix, 'separator': separator, 'bytes': size})
    require(sum(item['bytes'] for item in result) <= LIMIT // 2, 'Cold-copy limit is 2 GiB of volume data')
    return {'volumes': result, 'bytes': sum(item['bytes'] for item in result), 'running': running, 'free': shutil.disk_usage(ROOT.parent).free}


def export(app, move):
    directory = workspace(move)
    target = directory / 'volumes.tar'
    require(not target.exists(), 'Archive already exists; no automatic overwrite')
    plan = inspect(app)
    names = {item['name'] for item in plan['volumes']}
    for container in containers():
        if container.get('State', {}).get('Running'):
            labels = container.get('Config', {}).get('Labels') or {}
            require(labels.get('coolify.applicationUuid') != app and labels.get('com.docker.compose.project') != app, 'Source stack is still running')
            require(not any(mount.get('Name') in names for mount in container.get('Mounts', [])), 'A running container still uses these volumes')
    require(shutil.disk_usage(directory).free > LIMIT + 1073741824, 'Insufficient source archive space; keep 1 GiB reserve')
    metadata = json.dumps({'application': app, 'volumes': plan['volumes']}).encode()
    with target.open('xb') as output:
        os.chmod(target, 0o600)
        with tarfile.open(fileobj=BoundedWriter(output), mode='w|') as archive:
            info = tarfile.TarInfo('.olympra-manifest.json')
            info.size, info.mode = len(metadata), 0o600
            archive.addfile(info, io.BytesIO(metadata))
            for item in plan['volumes']:
                archive.add(volume(item['name'], app), arcname=item['suffix'], recursive=True)
    target.chmod(0o600)
    require(target.stat().st_size <= LIMIT, 'Archive exceeds transfer limit')
    result = {'bytes': target.stat().st_size, 'sha256': checksum(target), 'volumes': plan['volumes']}
    (directory/'manifest.json').write_text(json.dumps(result))
    return result


def checksum(file):
    digest = hashlib.sha256()
    with file.open('rb') as source:
        for chunk in iter(lambda: source.read(1048576), b''):
            digest.update(chunk)
    return digest.hexdigest()


def receive(move, size, digest, name='volumes.tar'):
    size = int(size)
    require(0 < size <= LIMIT and re.fullmatch(r'[a-f0-9]{64}', digest), 'Invalid archive descriptor')
    directory = workspace(move)
    require(shutil.disk_usage(directory).free > size*2 + 104857600, 'Insufficient destination space')
    target = directory/name
    require(not target.exists(), 'Destination archive exists; no automatic overwrite')
    count = 0
    with target.open('xb') as output:
        os.chmod(target, 0o600)
        while True:
            chunk = sys.stdin.buffer.read(1048576)
            if not chunk:
                break
            count += len(chunk)
            require(count <= size, 'Archive exceeds expected length')
            output.write(chunk)
    require(count == size and checksum(target) == digest, 'Archive checksum mismatch')
    return {'ok': True, 'sha256': digest}


def restore(move, app):
    identifier(app)
    archive_path = workspace(move)/'volumes.tar'
    require(archive_path.is_file() and not archive_path.is_symlink(), 'Missing archive')
    with tarfile.open(archive_path, 'r') as archive:
        entries = archive.getmembers()
        require(len(entries) <= 100000, 'Too many archive entries')
        metadata = archive.getmember('.olympra-manifest.json')
        require(metadata.isfile() and metadata.size <= 16384, 'Invalid volume manifest')
        manifest = json.loads(archive.extractfile(metadata).read())
        mapping = {}
        for item in manifest['volumes']:
            suffix = item['suffix']
            require(re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,80}', suffix), 'Unsafe volume suffix')
            separator = item.get('separator', '_')
            require(separator in ('_', '-') and volume_suffix(app+separator+suffix, app) == (suffix, separator), 'Unsafe volume name')
            require(suffix not in mapping, 'Duplicate volume suffix')
            name = app+separator+suffix
            require(not docker('volume', 'ls', '--format', '{{.Name}}', '--filter', 'name=^'+name+'$'), 'Target volume exists; no automatic overwrite')
            mapping[suffix] = name
        seen = set()
        for entry in entries:
            require(entry.name not in seen, 'Duplicate archive entry')
            seen.add(entry.name)
            if entry.name == '.olympra-manifest.json':
                continue
            parts = pathlib.PurePosixPath(entry.name).parts
            require(parts and parts[0] in mapping and not entry.name.startswith('/') and '..' not in parts, 'Unsafe archive path')
            require(entry.isfile() or entry.isdir() or entry.issym(), 'Unsupported archive entry')
            require(not entry.issym() or not pathlib.PurePosixPath(entry.linkname).is_absolute() and '..' not in pathlib.PurePosixPath(entry.linkname).parts, 'Unsafe archive symlink')
        for suffix, name in mapping.items():
            docker('volume', 'create', '--label', 'com.docker.compose.project='+app, '--label', 'com.docker.compose.volume='+suffix, name)
            mount = volume(name, app)
            require(not any(mount.iterdir()), 'Target volume is not empty')
            for entry in entries:
                parts = pathlib.PurePosixPath(entry.name).parts
                if not parts or parts[0] != suffix:
                    continue
                relative = '/'.join(parts[1:]) or '.'
                original = entry.replace(name=relative)
                def checked(info, destination):
                    clean = tarfile.data_filter(info, destination)
                    return clean.replace(uid=original.uid, gid=original.gid, mode=original.mode & 0o777) if clean else None
                archive.extract(original, path=mount, filter=checked, numeric_owner=True)
    return {'ok': True, 'volumes': len(mapping)}


def main():
    require(os.geteuid() == 0, 'Technical root execution required')
    require(sys.version_info >= (3, 12), 'Migration requires Python 3.12 or newer')
    action = sys.argv[1]
    if action == 'capabilities':
        docker_root = docker('info', '--format', '{{.DockerRootDir}}')
        result = {'python': sys.version.split()[0], 'free': shutil.disk_usage(ROOT.parent).free, 'dockerFree': shutil.disk_usage(docker_root).free}
    elif action == 'inspect':
        result = inspect(sys.argv[2])
    elif action == 'images':
        result = images(sys.argv[2])
    elif action == 'release-image':
        result = release_image(*sys.argv[2:5])
    elif action == 'export-release-image':
        result = export_release_image(*sys.argv[2:6])
    elif action == 'export':
        result = export(sys.argv[2], sys.argv[3])
    elif action in {'read', 'read-release-image'}:
        source = workspace(sys.argv[2])/('image.tar' if action == 'read-release-image' else 'volumes.tar')
        require(source.is_file() and not source.is_symlink() and source.stat().st_size <= LIMIT, 'Invalid source archive')
        with source.open('rb') as stream:
            shutil.copyfileobj(stream, sys.stdout.buffer, 1048576)
        return
    elif action == 'receive':
        result = receive(*sys.argv[2:5])
    elif action == 'receive-release-image':
        result = receive(*sys.argv[2:5], name='image.tar')
    elif action == 'restore':
        result = restore(*sys.argv[2:4])
    elif action == 'restore-release-image':
        result = restore_release_image(*sys.argv[2:6])
    elif action == 'cleanup-release-image':
        directory = workspace(sys.argv[2])
        source = directory / 'image.tar'
        require(source.is_file() and not source.is_symlink(), 'Missing image archive')
        source.unlink()
        if not any(directory.iterdir()):
            directory.rmdir()
        result = {'ok': True}
    else:
        raise ValueError('Unsupported operation')
    print(json.dumps(result))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps({'ok': False, 'error': str(error)[:300]}), file=sys.stderr)
        sys.exit(1)
