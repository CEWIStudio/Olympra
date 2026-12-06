import base64
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import tarfile
import tempfile
import unittest
from unittest.mock import patch

with patch('os.getuid', return_value=1000, create=True):
    spec = importlib.util.spec_from_file_location('target', Path(__file__).with_name('target.py'))
    target = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(target)

hub_spec = importlib.util.spec_from_file_location('hub_docker_inventory', Path(__file__).with_name('hub-docker-inventory.py'))
hub_docker_inventory = importlib.util.module_from_spec(hub_spec)
hub_spec.loader.exec_module(hub_docker_inventory)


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
    def test_hub_collector_uses_system_socket_and_only_summary_fields(self):
        row = '{"Names":"olympra-app","Image":"olympra","Status":"Up","Ports":""}'
        with patch.object(subprocess, 'run', return_value=subprocess.CompletedProcess([], 0, stdout=row)) as run:
            result = hub_docker_inventory.collect()
        self.assertEqual([json.loads(row)], result['containers'])
        command = run.call_args.args[0]
        self.assertEqual(['/usr/bin/docker', '--host', 'unix:///run/docker.sock', 'ps', '--all', '--format'], command[:-1])
        self.assertNotIn('.Command', command[-1])
        self.assertNotIn('.Labels', command[-1])

    def test_system_inventory_survives_a_rootless_docker_failure(self):
        data = {'observedAt': '2026-11-22T21:05:00Z', 'containers': [{'Names': 'olympra-app'}]}

        def command(args):
            if args[0] == 'docker':
                raise RuntimeError('rootless daemon unavailable')
            return '[]'

        with patch.object(target, 'command', side_effect=command), patch.object(target, 'system_docker_inventory', return_value=data):
            snapshot = target.inventory()
        self.assertIsNone(snapshot['containers'])
        self.assertEqual(data, snapshot['systemDocker'])
        self.assertEqual([], snapshot['services'])

    def test_system_docker_summary_requires_a_root_owned_non_writable_file(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'inventory.json'
            data = {'observedAt': '2026-11-22T21:05:00Z', 'containers': [{'Names': 'olympra-app'}]}
            self.assertIsNone(target.system_docker_inventory(path))
            path.write_text(json.dumps(data), encoding='utf-8')
            with patch.object(Path, 'stat', return_value=os.stat_result((0o100640, 0, 0, 1, 0, 0, path.stat().st_size, 0, 0, 0))):
                self.assertEqual(data, target.system_docker_inventory(path))
            with patch.object(Path, 'stat', return_value=os.stat_result((0o100660, 0, 0, 1, 0, 0, 10, 0, 0, 0))):
                self.assertIsNone(target.system_docker_inventory(path))

    def test_deployment_uses_olympra_container_image_label_and_cleans_build_directory(self):
        calls = []
        def fake_command(arguments, timeout=60):
            calls.append(arguments)
            if arguments[:3] == ['docker', 'image', 'inspect']:
                return 'sha256:' + 'b' * 64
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
            run = next(call for call in calls if call[:2] == ['docker', 'run'])
            self.assertEqual('olympra/demo:' + 'a' * 40, run[-1])
            self.assertEqual([], list(release_root.iterdir()))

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
