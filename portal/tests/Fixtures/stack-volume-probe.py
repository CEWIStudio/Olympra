import hashlib
import importlib.util
import io
import json
import pathlib
import sys
import tarfile
import tempfile
import types
import unittest

spec = importlib.util.spec_from_file_location('stack_volumes', sys.argv.pop(1))
helper = importlib.util.module_from_spec(spec)
spec.loader.exec_module(helper)


class VolumeProbe(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='olympra-volume-probe-')
        self.root = pathlib.Path(self.temp.name)
        self.source = self.root/'source-volume'
        self.source.mkdir()
        (self.source/'visits.txt').write_text('42')
        self.volumes = {'sourceapp_data': self.source}
        self.old_disk = helper.shutil.disk_usage
        helper.shutil.disk_usage = lambda directory: types.SimpleNamespace(free=20*1024**3)
        helper.ROOT = self.root/'source-archives'
        helper.docker = self.docker
        helper.containers = lambda: []
        helper.inspect = lambda app: {'bytes': 2, 'volumes': [{'name': 'sourceapp_data', 'suffix': 'data', 'bytes': 2}]}

    def tearDown(self):
        helper.shutil.disk_usage = self.old_disk
        self.temp.cleanup()

    def docker(self, *args):
        if args[:2] == ('volume', 'inspect'):
            name = args[2]
            return json.dumps([{'Name': name, 'Driver': 'local', 'Options': None, 'Mountpoint': str(self.volumes[name])}])
        if args[:2] == ('volume', 'ls'):
            if '--filter' in args:
                name = args[args.index('--filter')+1].removeprefix('name=^').removesuffix('$')
                return name if name in self.volumes else ''
            return '\n'.join(self.volumes)
        if args[:2] == ('volume', 'create'):
            name = args[-1]
            path = self.root/name
            path.mkdir()
            self.volumes[name] = path
            return name
        raise AssertionError(args)

    def test_cold_archive_roundtrip_preserves_source_and_data(self):
        meta = helper.export('sourceapp', 'move1')
        archive = helper.ROOT/'move1'/'volumes.tar'
        content = archive.read_bytes()
        self.assertEqual(hashlib.sha256(content).hexdigest(), meta['sha256'])
        helper.ROOT = self.root/'target-archives'
        old_stdin = sys.stdin
        try:
            sys.stdin = types.SimpleNamespace(buffer=io.BytesIO(content))
            helper.receive('move1', str(len(content)), meta['sha256'])
        finally:
            sys.stdin = old_stdin
        self.assertTrue(helper.restore('move1', 'targetapp')['ok'])
        self.assertEqual((self.volumes['targetapp_data']/'visits.txt').read_text(), '42')
        self.assertEqual((self.source/'visits.txt').read_text(), '42')
        with self.assertRaises(ValueError):
            helper.restore('move1', 'targetapp')

    def test_oversized_output_is_rejected_before_writing(self):
        sink = io.BytesIO()
        bounded = helper.BoundedWriter(sink)
        bounded.count = helper.LIMIT - 1
        with self.assertRaises(ValueError):
            bounded.write(b'two')
        self.assertEqual(sink.getvalue(), b'')

    def test_coolify_native_agentos_volume_is_restored_under_the_target_application(self):
        suffix = 'olympra-' + 'a'*32 + '-agentos'
        name = 'sourceapp-' + suffix
        self.volumes = {name: self.source}
        helper.inspect = lambda app: {'bytes': 2, 'volumes': [{'name': name, 'suffix': suffix, 'separator': '-', 'bytes': 2}]}
        helper.export('sourceapp', 'native')
        self.assertTrue(helper.restore('native', 'targetapp')['ok'])
        self.assertEqual((self.volumes['targetapp-' + suffix]/'visits.txt').read_text(), '42')
        self.assertIsNone(helper.volume_suffix('otherapp-' + suffix, 'sourceapp'))
        self.assertIsNone(helper.volume_suffix('sourceapp-home', 'sourceapp'))

    def test_foreign_volumes_and_identifiers_are_refused(self):
        with self.assertRaises(ValueError):
            helper.volume('otherstack_data', 'sourceapp')
        for value in ('../escape', 'a;touch', '/root', 'a\nb'):
            with self.assertRaises(ValueError):
                helper.identifier(value)

    def test_archive_traversal_and_absolute_symlinks_are_rejected(self):
        for index, malicious in enumerate(('escape', 'link')):
            move = 'bad'+str(index)
            folder = helper.workspace(move)
            metadata = json.dumps({'application': 'sourceapp', 'volumes': [{'suffix': 'data'}]}).encode()
            with tarfile.open(folder/'volumes.tar', 'w') as archive:
                header = tarfile.TarInfo('.olympra-manifest.json')
                header.size = len(metadata)
                archive.addfile(header, io.BytesIO(metadata))
                header = tarfile.TarInfo('../../escape' if malicious == 'escape' else 'data/link')
                if malicious == 'link':
                    header.type = tarfile.SYMTYPE
                    header.linkname = '/etc/passwd'
                archive.addfile(header)
            with self.assertRaises(ValueError):
                helper.restore(move, 'targetapp')
            self.assertNotIn('targetapp_data', self.volumes)

    def test_upload_checksum_mismatch_is_not_accepted(self):
        old_stdin = sys.stdin
        try:
            sys.stdin = types.SimpleNamespace(buffer=io.BytesIO(b'wrong'))
            with self.assertRaises(ValueError):
                helper.receive('badchecksum', '5', 'a'*64)
        finally:
            sys.stdin = old_stdin

    def test_release_image_requires_one_running_image_with_the_reviewed_revision(self):
        revision = 'a'*40
        expected = 'sha256:'+'b'*64
        container = {
            'Image': expected,
            'State': {'Running': True},
            'Config': {'Image': 'olympra/app:fixture', 'Labels': {
                'coolify.applicationUuid': 'sourceapp',
                'com.docker.compose.service': 'web',
            }},
        }
        helper.docker = lambda *args: json.dumps([{
            'Config': {'Labels': {'org.opencontainers.image.revision': revision}},
        }])
        helper.containers = lambda: [container]
        self.assertEqual(helper.release_image('sourceapp', 'web', revision), {
            'revision': revision, 'imageId': expected, 'references': ['olympra/app:fixture'],
        })
        with self.assertRaises(ValueError):
            helper.release_image('sourceapp', 'web', 'c'*40)
        helper.containers = lambda: [container, {**container, 'Image': 'sha256:'+'d'*64}]
        with self.assertRaises(ValueError):
            helper.release_image('sourceapp', 'web', revision)

    def test_image_import_rejects_archive_with_existing_tag_assignment(self):
        folder = helper.workspace('imagefixture')
        manifest = json.dumps([{'RepoTags': ['production:latest']}]).encode()
        with tarfile.open(folder/'image.tar', 'w') as archive:
            entry = tarfile.TarInfo('manifest.json')
            entry.size = len(manifest)
            archive.addfile(entry, io.BytesIO(manifest))
        with self.assertRaisesRegex(ValueError, 'Image must be untagged'):
            helper.restore_release_image('imagefixture', 'targetapp', 'a'*40, 'b'*64)


unittest.main()
