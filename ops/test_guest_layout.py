import importlib.util
import json
import os
from pathlib import Path
import sys
import tempfile
import types
import unittest
from unittest.mock import patch

helper = Path(__file__).parents[1]/'portal/resources/provisioning/guest-layout.py'
with patch.dict(sys.modules, {'pwd': types.SimpleNamespace()}):
    spec = importlib.util.spec_from_file_location('guest_layout', helper)
    layout = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(layout)


class GuestLayoutTest(unittest.TestCase):
    def test_creation_is_immutable_and_preserves_existing_data(self):
        with tempfile.TemporaryDirectory() as folder:
            parent = Path(folder).resolve()
            root = parent/'dse'
            metadata = parent/'etc'/'paths.json'
            owners = {}
            original_stat = Path.stat
            def unix_stat(path, *args, **kwargs):
                result = list(original_stat(path, *args, **kwargs))
                result[0] &= ~0o077
                result[4] = owners.get(str(path), 0)
                return os.stat_result(result)
            def chown(path, uid, gid):
                owners[str(path)] = uid
            with patch.object(Path, 'stat', unix_stat), patch.object(os, 'chown', chown, create=True):
                result = layout.configure(root, 1001, 1001, metadata, parent)
                self.assertEqual(str(root/'apps'), result['apps'])
                (root/'apps'/'keep.txt').write_text('preserved')
                self.assertEqual(result, layout.configure(root, 1001, 1001, metadata, parent))
                with self.assertRaises(ValueError):
                    layout.configure(parent/'other', 1001, 1001, metadata, parent)
                self.assertEqual('preserved', (root/'apps'/'keep.txt').read_text())
                self.assertEqual(str(root), json.loads(metadata.read_text())['root'])

    def test_existing_nonempty_directory_and_traversal_are_not_adopted(self):
        with tempfile.TemporaryDirectory() as folder:
            parent=Path(folder).resolve()
            root=parent/'dse';root.mkdir();(root/'foreign').write_text('keep')
            with self.assertRaises(ValueError):
                layout.configure(root, 1001, 1001, parent/'paths.json', parent)
            with self.assertRaises(ValueError):
                layout.configure(parent/'..'/'escape', 1001, 1001, parent/'paths.json', parent)
            self.assertEqual('keep', (root/'foreign').read_text())
