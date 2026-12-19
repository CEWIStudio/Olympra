"""Run with python3 tests/test_waha_qr.py from portal. No real session or Docker access."""
import contextlib
import io
import json
from pathlib import Path
import sys
import unittest
from unittest.mock import patch

SCRIPT = Path(__file__).resolve().parents[1] / 'resources/provisioning/stack-waha-qr.py'


class WahaQrTest(unittest.TestCase):
    def run_reader(self, image='devlikeapro/waha@sha256:' + 'a'*64, response=b'{"status":"WORKING","other":"private"}', line='waha-zakelijk'):
        out = io.StringIO()
        def resolve(uuid, service):
            self.assertEqual((uuid, service), ('demo', line))
            return {'Id': 'container', 'Config': {'Image': image}}
        with patch.object(sys, 'argv', ['-', 'demo', line, 'qr']), contextlib.redirect_stdout(out):
            exec(SCRIPT.read_text(), {'resolve_target': resolve, 'docker': lambda *args: response,
                                     'sys': sys, 're': __import__('re'), 'json': json})
        return json.loads(out.getvalue())

    def test_connected_exposes_only_status(self):
        self.assertEqual(self.run_reader(), {'status': 'WORKING'})

    def test_private_connected(self):
        self.assertEqual(self.run_reader(line='waha-prive'), {'status': 'WORKING'})

    def test_private_pairing(self):
        qr = {'status': 'SCAN_QR_CODE', 'png': 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='}
        self.assertEqual(self.run_reader(line='waha-prive', response=json.dumps(qr)), qr)

    def test_unknown_service(self):
        with self.assertRaises(SystemExit):
            self.run_reader(line='waha-other')

    def test_wrong_image(self):
        with self.assertRaises(SystemExit):
            self.run_reader('other/waha:latest')

    def test_invalid_qr(self):
        with self.assertRaises(SystemExit):
            self.run_reader(response=b'{"status":"SCAN_QR_CODE","png":"not-png"}')


if __name__ == '__main__':
    unittest.main()
