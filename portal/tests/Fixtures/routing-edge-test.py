import importlib.util
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch


script = Path(__file__).resolve().parents[2] / 'resources/provisioning/routing-edge-install.py'
spec = importlib.util.spec_from_file_location('routing_edge_install', script)
installer = importlib.util.module_from_spec(spec)
spec.loader.exec_module(installer)


class RoutingEdgeTest(unittest.TestCase):
    def test_only_traefik_is_recreated_and_failed_recreation_restores_original(self):
        for fail in (False, True):
            with self.subTest(fail=fail), tempfile.TemporaryDirectory() as work:
                workdir = Path(work)
                base = workdir / 'compose.yaml'
                base.write_text('services: {}')
                override = workdir / 'compose.override.yaml'
                project = 'edge'
                directory = workdir / 'routes' / project
                args = ['--entrypoints.web.address=:80']
                container = {'Args': args, 'Mounts': [], 'Config': {'Labels': {
                    'com.docker.compose.project': project,
                    'com.docker.compose.project.working_dir': work,
                    'com.docker.compose.project.config_files': str(base),
                    'com.docker.compose.config-hash': 'initial',
                }}}
                restarted = []

                def compose(*command, **kwargs):
                    amended = str(override) in command
                    if '--hash' in command:
                        return 'traefik initial'
                    if 'config' in command:
                        service = {'command': args, 'image': 'traefik:v3'}
                        if amended:
                            service.update(json.loads(override.read_text())['services']['traefik'])
                        return json.dumps({'services': {'traefik': service}})
                    self.assertEqual(command[-1], 'traefik')
                    self.assertIn('--no-deps', command)
                    restarted.append(amended)
                    if amended and fail:
                        raise subprocess.CalledProcessError(1, command)

                with (patch.object(installer, 'ROUTE_ROOT', directory.parent),
                      patch.object(installer, 'secure_path', return_value=True),
                      patch.object(installer, 'running_traefik', return_value=container),
                      patch.object(installer, 'discover', return_value=('web', directory)),
                      patch.object(installer, 'command', side_effect=compose)):
                    if fail:
                        with self.assertRaises(subprocess.CalledProcessError):
                            installer.attach_directory(container, 'web', 80)
                    else:
                        self.assertEqual(installer.attach_directory(container, 'web', 80), (directory, str(override), True))
                self.assertEqual(restarted, [True, False] if fail else [True])
                self.assertEqual(override.exists(), not fail)
                self.assertTrue(directory.is_dir())

    def test_detects_missing_provider_and_preserves_existing_file_provider(self):
        container = {'Args': ['--entrypoints.web.address=:80'], 'Config': {'Env': []}}
        self.assertEqual(installer.discover(container, 80), ('web', None))
        container['Args'].append('--providers.file.filename=/etc/traefik/routes.yaml')
        with self.assertRaises(ValueError):
            installer.discover(container, 80)


if __name__ == '__main__':
    unittest.main()
