import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('listener', Path(__file__).with_name('apache-listener.py'))
listener = importlib.util.module_from_spec(spec)
spec.loader.exec_module(listener)


class NetworkPolicyTest(unittest.TestCase):
    def test_only_missing_global_listener_is_added(self):
        self.assertTrue(listener.needs_listener(['Listen 9443\n# Listen 443']))
        self.assertFalse(listener.needs_listener(['Listen 9443', '  Listen 443 https']))
        with self.assertRaises(ValueError):
            listener.needs_listener(['Listen 127.0.0.1:443'])

    def test_firewall_is_separate_persistent_and_ipv4_ipv6(self):
        source = Path(__file__).with_name('restrict-management.sh').read_text()
        self.assertIn('table inet olympra_management', source)
        self.assertIn('policy drop', source)
        self.assertIn('tcp dport { 22, 443 } accept', source)
        self.assertIn('ct state established,related accept', source)
        self.assertIn('iifname "lo" accept', source)
        self.assertIn('{ 80, 8443, 8444, 8445, 9080, 9443 }', source)
        self.assertNotIn('flush ruleset', source)
        self.assertIn('nft --check --file', source)
        self.assertIn('systemctl enable --now', source)

    def test_legacy_port_is_restricted_after_https_validation(self):
        source = Path(__file__).with_name('install-hub.sh').read_text()
        ready = source.index('portal_cutover=ready')
        staged = source.index('keep-legacy-portal', ready)
        healthy = source.index('olympra_https_health "$FQDN" "$CA" "$OLYMPRA_HTTPS_PORT"', staged)
        final = source.index('bash "$SOURCE/ops/restrict-management.sh" "$FQDN"', healthy)
        committed = source.index('> /etc/olympra/network-profile', final)
        self.assertLess(ready, staged)
        self.assertLess(staged, healthy)
        self.assertLess(healthy, final)
        self.assertLess(final, committed)
        self.assertIn('"$stage/previous-env" /opt/olympra/.env', source)


if __name__ == '__main__':
    unittest.main()
