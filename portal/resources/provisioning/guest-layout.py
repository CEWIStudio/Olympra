#!/usr/bin/python3
"""Create an immutable, root-owned layout for a newly managed guest."""
import json
import os
from pathlib import Path
import pwd
import re
import sys


def require(condition, message):
    if not condition:
        raise ValueError(message)


def configure(root, uid, gid, metadata=Path('/etc/olympra/guest-paths.json'), parent=Path('/srv')):
    root = Path(root)
    require(root.parent == parent and re.fullmatch(r'[a-z][a-z0-9_-]{0,47}', root.name), 'Invalid guest root')
    require(parent.is_dir() and parent.resolve() == parent and parent.stat().st_uid == 0, 'Untrusted parent')
    expected = {'root': str(root), 'apps': str(root/'apps'), 'stacks': str(root/'stacks'), 'storage': str(root/'storage')}
    require(not metadata.is_symlink() and not root.is_symlink(), 'Symlink refused')
    existing = metadata.exists()
    if existing:
        require(metadata.is_file() and metadata.stat().st_uid == 0 and metadata.stat().st_mode & 0o022 == 0 and metadata.stat().st_size < 4096, 'Untrusted metadata')
        require(json.loads(metadata.read_text()) == expected, 'Guest root already fixed; migration required')
    elif root.exists():
        require(root.is_dir() and not any(root.iterdir()), 'Existing nonempty root is not adopted')
    if not root.exists():
        root.mkdir(mode=0o755)
    require(root.is_dir() and root.resolve() == root and root.stat().st_uid == 0 and root.stat().st_mode & 0o022 == 0, 'Untrusted guest root')
    root.chmod(0o755)  # The rootless deploy account must traverse the root despite umask 077.
    for name, owner, group in [('apps', uid, gid), ('stacks', 0, 0), ('storage', 0, 0)]:
        directory = root/name
        if not directory.exists() and not directory.is_symlink():
            directory.mkdir(mode=0o700)
            os.chown(directory, owner, group)
        require(directory.is_dir() and not directory.is_symlink() and directory.stat().st_uid == owner and directory.stat().st_mode & 0o077 == 0, 'Untrusted or exposed layout directory')
    if not existing:
        require(metadata.parent.resolve() == metadata.parent, 'Metadata parent symlink refused')
        metadata.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
        require(metadata.parent.stat().st_uid == 0 and metadata.parent.stat().st_mode & 0o022 == 0, 'Untrusted metadata directory')
        metadata.parent.chmod(0o755)
        with metadata.open('x') as stream:
            json.dump(expected, stream)
        metadata.chmod(0o644)
    return expected


if __name__ == '__main__':
    require(os.geteuid() == 0, 'Root required')
    require(len(sys.argv) == 2 and re.fullmatch(r'/srv/[a-z][a-z0-9_-]{0,47}', sys.argv[1]), 'Invalid root')
    owner = pwd.getpwnam('olympra-apps')
    configure(sys.argv[1], owner.pw_uid, owner.pw_gid)
