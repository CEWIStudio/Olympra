#!/usr/bin/env python3
"""One-time compatibility reader. Old names are confined to this migration."""
import argparse
import hashlib
import os
from pathlib import Path
import shutil
import stat
import tempfile


LEGACY_DIRECTORIES = (
    (Path('/var/lib/dsehub'), Path('/var/lib/olympra-installer')),
    (Path('/root/dsehub-secrets'), Path('/root/olympra-secrets')),
    (Path('/opt/dsehub'), Path('/opt/olympra/installer')),
    (Path('/etc/ansible/roles/dse_baseline'), Path('/etc/ansible/roles/olympra_baseline')),
)
LEGACY_EMBEDDED_DIRECTORIES = (
    (Path('/opt/olympra/installer/ansible/roles/dse_baseline'), Path('/opt/olympra/installer/ansible/roles/olympra_baseline')),
)


def reject_symlink_parents(path):
    for item in (path, *path.parents):
        if item.is_symlink():
            raise RuntimeError(f'Migratie weigert symlink: {item}')


def snapshot(root):
    result = {}
    for item in (root, *sorted(root.rglob('*'))):
        if item.is_symlink():
            raise RuntimeError(f'Migratie weigert symlink: {item}')
        info = item.stat()
        metadata = (stat.S_IMODE(info.st_mode), info.st_uid, info.st_gid)
        if item.is_file():
            digest = hashlib.sha256(item.read_bytes()).hexdigest()
            result[str(item.relative_to(root))] = ('file', metadata, digest)
        elif item.is_dir():
            result[str(item.relative_to(root))] = ('dir', metadata)
        else:
            raise RuntimeError(f'Migratie weigert bijzonder bestand: {item}')
    return result


def copy_tree(source, target):
    shutil.copytree(source, target)
    for item in (source, *source.rglob('*')):
        copied = target / item.relative_to(source)
        info = item.stat()
        if hasattr(os, 'chown'):
            os.chown(copied, info.st_uid, info.st_gid)
        shutil.copystat(item, copied)


def migrate_directories(pairs, apply=False):
    planned = []
    for source, destination in pairs:
        if not source.exists() and not source.is_symlink():
            continue
        if source.resolve() == destination.resolve() or source.resolve() in destination.resolve().parents or destination.resolve() in source.resolve().parents:
            raise RuntimeError('Migratiepaden mogen elkaar niet overlappen.')
        reject_symlink_parents(source)
        reject_symlink_parents(destination)
        if not source.is_dir():
            raise RuntimeError(f'Geen directory: {source}')
        expected = snapshot(source)
        if destination.exists() and snapshot(destination) != expected:
            raise RuntimeError(f'Conflicterende installatiemappen: {source} en {destination}. Niets wordt overschreven.')
        planned.append((source, destination, expected))
    for source, destination, expected in planned:
        print(f'Installatiemigratie: {source} -> {destination}')
        if not apply:
            continue
        if not destination.exists():
            destination.parent.mkdir(parents=True, exist_ok=True)
            staging_parent = Path(tempfile.mkdtemp(prefix='.olympra-migration-', dir=destination.parent))
            try:
                staging = staging_parent / 'data'
                copy_tree(source, staging)
                if snapshot(staging) != expected:
                    raise RuntimeError('Kopiecontrole mislukt; oorspronkelijke bestanden blijven behouden.')
                os.rename(staging, destination)
            finally:
                shutil.rmtree(staging_parent)
        reject_symlink_parents(source)
        reject_symlink_parents(destination)
        if snapshot(destination) != expected or snapshot(source) != expected:
            raise RuntimeError('Verificatie na publicatie mislukt; oorspronkelijke bestanden blijven behouden.')
        # Both paths are allowlisted, have no symlink ancestors and match byte/owner/mode metadata.
        shutil.rmtree(source)


def migrate_repository(apply=False, paths=None):
    old_key, old_list, new_key, new_list = paths or (
        Path('/usr/share/keyrings/dsehub-foreman.gpg'),
        Path('/etc/apt/sources.list.d/dsehub-foreman.list'),
        Path('/usr/share/keyrings/olympra-foreman.gpg'),
        Path('/etc/apt/sources.list.d/olympra-foreman.list'),
    )
    if not old_key.exists() and not old_list.exists():
        return
    for path in (old_key, old_list, new_key, new_list):
        reject_symlink_parents(path)
    key = old_key.read_bytes() if old_key.exists() else new_key.read_bytes()
    content = old_list.read_text().replace(str(old_key), str(new_key)) if old_list.exists() else new_list.read_text()
    if not key or str(new_key) not in content or 'https://deb.theforeman.org/' not in content:
        raise RuntimeError('Oude repositoryconfiguratie niet herkenbaar; niets verwijderd.')
    if (new_key.exists() and new_key.read_bytes() != key) or (new_list.exists() and new_list.read_text() != content):
        raise RuntimeError('Conflicterende repositoryconfiguratie; niets overschreven.')
    if not apply:
        return
    if not new_key.exists():
        descriptor, temporary_name = tempfile.mkstemp(prefix='.olympra-key-', dir=new_key.parent)
        os.close(descriptor)
        temporary_key = Path(temporary_name)
        try:
            shutil.copy2(old_key, temporary_key)
            if temporary_key.read_bytes() != key:
                raise RuntimeError('Keyringkopie wijkt af; oude key blijft behouden.')
            os.rename(temporary_key, new_key)
        finally:
            if temporary_key.exists():
                temporary_key.unlink()
    if not new_list.exists():
        temporary = new_list.with_suffix('.list.olympra-migration')
        with temporary.open('x') as stream:
            stream.write(content)
        temporary.chmod(0o644)
        os.rename(temporary, new_list)
    if new_key.read_bytes() != key or new_list.read_text() != content:
        raise RuntimeError('Repositorykopie niet verifieerbaar; oude bestanden blijven behouden.')
    for old in (old_list, old_key):
        if old.exists():
            old.unlink()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--apply', action='store_true')
    args = parser.parse_args()
    migrate_repository(False)
    old_lock = Path('/run/lock/dsehub-install.lock')
    if args.apply and old_lock.exists():
        import fcntl
        reject_symlink_parents(old_lock)
        with old_lock.open('r+') as lock:
            try:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError as error:
                raise RuntimeError('Een oude installer draait nog; stop die eerst.') from error
            migrate_directories(LEGACY_DIRECTORIES, True)
            migrate_directories(LEGACY_EMBEDDED_DIRECTORIES, True)
            migrate_repository(True)
            old_lock.unlink()
    else:
        migrate_directories(LEGACY_DIRECTORIES, args.apply)
        migrate_directories(LEGACY_EMBEDDED_DIRECTORIES, args.apply)
        migrate_repository(args.apply)


if __name__ == '__main__':
    try:
        main()
    except (OSError, RuntimeError) as error:
        raise SystemExit(f'Installatiemigratie gestopt: {error}')
