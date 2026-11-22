import base64
import importlib.util
import io
import os
from pathlib import Path
import tarfile
import tempfile
import unittest
from unittest.mock import patch

with patch('os.getuid', return_value=1000, create=True):
    spec = importlib.util.spec_from_file_location('target', Path(__file__).with_name('target.py'))
    target = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(target)


def archive(name, content=b'FROM scratch', symlink=False):
    output = io.BytesIO()
    with tarfile.open(fileobj=output, mode='w:gz') as tar:
        member = tarfile.TarInfo(name)
        if symlink:
            member.type = tarfile.SYMTYPE
            member.linkname = '/etc/passwd'
            tar.addfile(member)
        else:
            member.size = len(content)
            tar.addfile(member, io.BytesIO(content))
    return base64.b64encode(output.getvalue()).decode()


class ExtractionTest(unittest.TestCase):
    def test_deployment_uses_olympra_container_image_label_and_release_directory(self):
        calls = []
        def fake_command(arguments, timeout=60):
            calls.append(arguments)
            if arguments[:2] == ['docker', 'inspect']:
                return '{"Running":true}'
            return ''
        with tempfile.TemporaryDirectory() as folder:
            release_root = Path(folder) / 'olympra-apps'
            with patch.object(target, 'ROOT', release_root), patch.object(target, 'command', side_effect=fake_command), patch.object(target.time, 'sleep'):
                result = target.deploy({'app': 'demo', 'sha': 'a' * 40, 'port': 20080, 'containerPort': 8080, 'archive': archive('project/Dockerfile')})
            self.assertEqual('olympra-demo', result['container'])
            build = next(call for call in calls if call[:2] == ['docker', 'build'])
            self.assertIn('olympra/demo:' + 'a' * 40, build)
            self.assertIn('olympra.commit=' + 'a' * 40, build)
            self.assertEqual(1, len(list(release_root.iterdir())))

    def test_guest_metadata_selects_custom_root_and_legacy_falls_back(self):
        with tempfile.TemporaryDirectory() as folder:
            metadata = Path(folder)/'paths.json'
            self.assertEqual(Path.home()/'olympra-apps', target.configured_root(metadata))
            metadata.write_text('{"root":"/srv/dse","apps":"/srv/dse/apps"}')
            original_stat = Path.stat
            def unix_stat(path, *args, **kwargs):
                result = list(original_stat(path, *args, **kwargs))
                if path == metadata:
                    result[0] &= ~0o022
                    result[4] = 0
                return os.stat_result(result)
            with patch.object(Path, 'resolve', lambda path: path), patch.object(Path, 'stat', unix_stat):
                self.assertEqual(Path('/srv/dse/apps'), target.configured_root(metadata))
            metadata.write_text('{"root":"/srv/../etc","apps":"/srv/../etc/apps"}')
            with self.assertRaises(ValueError):
                target.configured_root(metadata)

    def test_valid_gitlab_archive_strips_project_root(self):
        with tempfile.TemporaryDirectory() as folder:
            target.extract_archive(archive('project-sha/Dockerfile'), Path(folder))
            self.assertEqual((Path(folder) / 'Dockerfile').read_bytes(), b'FROM scratch')

    def test_traversal_absolute_names_and_symlinks_are_rejected(self):
        for name, symlink in [('project/../../escape', False), ('/tmp/escape', False), ('project/link', True)]:
            with self.subTest(name=name), tempfile.TemporaryDirectory() as folder:
                with self.assertRaises(ValueError):
                    target.extract_archive(archive(name, symlink=symlink), Path(folder))
                self.assertEqual(list(Path(folder).iterdir()), [])

    def test_duplicate_archive_files_are_rejected(self):
        with tempfile.TemporaryDirectory() as folder:
            encoded = archive('project/Dockerfile')
            target.extract_archive(encoded, Path(folder))
            with self.assertRaises(ValueError):
                target.extract_archive(encoded, Path(folder))


if __name__ == '__main__':
    unittest.main()
