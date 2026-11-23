import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('public_origin', Path(__file__).with_name('public-origin.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class PublicOriginTest(unittest.TestCase):
    def test_ip_and_fqdn_are_preserved(self):
        for host in ['192.0.2.10', 'olympra.example.test', '[2001:db8::10]']:
            self.assertEqual(module.authority('APP_URL=https://' + host + ':8444\nAPP_NAME=Olympra'), host + ':8444')

    def test_restricted_443_is_canonical(self):
        self.assertEqual(module.authority('APP_URL=https://host:443'), 'host')
        self.assertEqual(module.authority('APP_URL=https://host'), 'host')

    def test_quoted_url(self):
        self.assertEqual(module.authority('APP_URL="https://192.0.2.10:8444/"'), '192.0.2.10:8444')

    def test_unsafe_or_incompatible_origins_are_rejected(self):
        for value in ['http://host:8444', 'https://host:9443', 'https://user@host:8444', 'https://host:8444/path', 'https://host:8444?x=1', 'https://host:8444#x', 'https://host:8444 bad', 'https://host\\evil:8444', 'https://[bad]:8444']:
            with self.subTest(value=value), self.assertRaises(ValueError):
                module.authority('APP_URL=' + value)
        for text in ['', 'APP_URL=https://host:8444\nAPP_URL=https://other:8444']:
            with self.assertRaises(ValueError):
                module.authority(text)
