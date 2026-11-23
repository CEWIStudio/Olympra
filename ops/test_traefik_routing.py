import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('edge_routing', Path(__file__).with_name('traefik-routing.py'))
edge = importlib.util.module_from_spec(spec)
spec.loader.exec_module(edge)

class TraefikRoutingTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name).resolve()
        (self.root/'dynamic').mkdir(); (self.root/'state').mkdir()
        self.config = {'baseDomain': 'apps.example.test', 'entryPoint': 'web', 'internalEntryPoint': 'internal', 'allowedBackends': ['192.168.40.0/24'],
                       'directory': str(self.root/'dynamic'), 'stateDirectory': str(self.root/'state')}
        self.payload = {'action': 'apply', 'stack': '11111111-1111-4111-8111-111111111111', 'sequence': 1,
                        'domain': 'portal.apps.example.test', 'exposure': 'external', 'host': '192.168.40.23', 'port': 20080}
        self.route = self.root/'dynamic'/('olympra-'+self.payload['stack']+'.yml')
    def tearDown(self):
        self.temp.cleanup()
    def test_atomic_route_has_only_own_host_rule_and_private_backend(self):
        result = edge.handle(self.payload, self.config)
        document = json.loads(self.route.read_text())
        router = next(iter(document['http']['routers'].values()))
        self.assertEqual(router['rule'], 'Host(`portal.apps.example.test`)')
        self.assertEqual(router['entryPoints'], ['web'])
        backend = next(iter(document['http']['services'].values()))
        self.assertEqual(backend['loadBalancer']['servers'], [{'url': 'http://192.168.40.23:20080'}])
        self.assertEqual(result, edge.handle(self.payload, self.config))
    def test_moving_replaces_target_but_keeps_domain_and_rejects_stale_writes(self):
        edge.handle(self.payload, self.config)
        changed = dict(self.payload, sequence=2, host='192.168.40.24')
        edge.handle(changed, self.config)
        content = self.route.read_bytes()
        self.assertIn(b'192.168.40.24', content)
        for stale in [self.payload, dict(changed, host='192.168.40.25')]:
            with self.assertRaises(ValueError): edge.handle(stale, self.config)
            self.assertEqual(content, self.route.read_bytes())
    def test_interrupted_route_and_metadata_writes_can_be_replayed(self):
        metadata = self.root/'state'/(self.payload['stack']+'.json')
        for payload, failing_path in [(self.payload, self.route), (dict(self.payload, sequence=2, host='192.168.40.24'), metadata)]:
            with self.subTest(sequence=payload['sequence']):
                atomic = edge.atomic

                def interrupted(path, content, mode):
                    if path == failing_path:
                        raise OSError('simulated interruption')
                    atomic(path, content, mode)

                with patch.object(edge, 'atomic', side_effect=interrupted), self.assertRaises(OSError):
                    edge.handle(payload, self.config)
                result = edge.handle(payload, self.config)
                self.assertEqual(payload['sequence'], json.loads(metadata.read_text())['sequence'])
                self.assertIn(payload['host'].encode(), self.route.read_bytes())
                self.assertEqual(result, edge.handle(payload, self.config))
    def test_invalid_domain_network_path_and_port_cannot_change_existing_route(self):
        edge.handle(self.payload, self.config)
        content = self.route.read_bytes()
        for changes in [{'domain':'other.example.test'}, {'domain':'x.apps.example.test`) || Host(`admin.test'},
                        {'domain':'two.levels.apps.example.test'}, {'host':'127.0.0.1'}, {'host':'169.254.169.254'},
                        {'host':'192.168.50.1'}, {'port':22}, {'port':True}, {'stack':'../../etc/passwd'}]:
            with self.subTest(changes=changes), self.assertRaises(ValueError):
                edge.handle(dict(self.payload, sequence=2, **changes), self.config)
            self.assertEqual(content, self.route.read_bytes())
    def test_foreign_or_externally_modified_route_is_not_overwritten(self):
        self.route.write_text('foreign configuration')
        with self.assertRaises(ValueError): edge.handle(self.payload, self.config)
        self.assertEqual('foreign configuration', self.route.read_text())
        self.route.unlink(); edge.handle(self.payload, self.config)
        self.route.write_text('changed outside Olympra')
        with self.assertRaises(ValueError): edge.handle(dict(self.payload, sequence=2), self.config)
        self.assertEqual('changed outside Olympra', self.route.read_text())
    def test_internal_switch_removes_external_entrypoint_atomically(self):
        edge.handle(self.payload, self.config)
        edge.handle(dict(self.payload, sequence=2, exposure='internal'), self.config)
        document = json.loads(self.route.read_text())
        self.assertEqual(['internal'], next(iter(document['http']['routers'].values()))['entryPoints'])
        self.assertNotIn('"web"', self.route.read_text())
    def test_ping_reports_contract_without_creating_routes(self):
        self.assertEqual({'ok':True, 'protocol':1, 'baseDomain':'apps.example.test', 'entryPoint':'web', 'internalEntryPoint':'internal'}, edge.handle({'action':'ping'}, self.config))
        self.assertEqual([], list((self.root/'dynamic').iterdir()))
