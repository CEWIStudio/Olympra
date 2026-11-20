import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('migration', Path(__file__).with_name('migrate-legacy.py'))
migration = importlib.util.module_from_spec(spec)
spec.loader.exec_module(migration)


class MigrationTest(unittest.TestCase):
    def test_absent_legacy_source_does_not_reject_a_managed_destination_alias(self):
        with tempfile.TemporaryDirectory() as root:
            source, target = Path(root) / 'absent-old', Path(root) / 'managed-new'
            target.mkdir()
            (target / 'existing-data').write_text('keep')
            with patch.object(migration, 'reject_symlink_parents', side_effect=RuntimeError('alias')) as guard:
                migration.migrate_directories([(source, target)], True)
            guard.assert_not_called()
            self.assertEqual('keep', (target / 'existing-data').read_text())

    def test_existing_legacy_source_still_requires_path_validation(self):
        with tempfile.TemporaryDirectory() as root:
            source, target = Path(root) / 'old', Path(root) / 'new'
            source.mkdir()
            (source / 'data').write_text('preserved')
            with patch.object(migration, 'reject_symlink_parents', side_effect=RuntimeError('unsafe path')):
                with self.assertRaises(RuntimeError):
                    migration.migrate_directories([(source, target)], True)
            self.assertEqual('preserved', (source / 'data').read_text())
            self.assertFalse(target.exists())

    def test_check_is_read_only_and_apply_preserves_status_and_secrets(self):
        with tempfile.TemporaryDirectory() as root:
            source, target = Path(root) / 'old', Path(root) / 'new'
            source.mkdir()
            (source / 'started').write_text('')
            (source / 'secret').write_text('keep-this-password')
            (source / 'secret').chmod(0o600)
            before = migration.snapshot(source)
            migration.migrate_directories([(source, target)])
            self.assertTrue(source.exists())
            self.assertFalse(target.exists())
            migration.migrate_directories([(source, target)], True)
            self.assertFalse(source.exists())
            self.assertEqual(before, migration.snapshot(target))
            self.assertEqual('keep-this-password', (target / 'secret').read_text())
            migration.migrate_directories([(source, target)], True)

    def test_conflicting_target_is_rejected_before_any_copy(self):
        with tempfile.TemporaryDirectory() as root:
            source, target = Path(root) / 'old', Path(root) / 'new'
            source.mkdir()
            target.mkdir()
            (source / 'secret').write_text('original')
            (target / 'secret').write_text('other')
            with self.assertRaises(RuntimeError):
                migration.migrate_directories([(source, target)], True)
            self.assertEqual('original', (source / 'secret').read_text())
            self.assertEqual('other', (target / 'secret').read_text())

    def test_failed_copy_verification_preserves_the_original(self):
        with tempfile.TemporaryDirectory() as root:
            source, target = Path(root) / 'old', Path(root) / 'new'
            source.mkdir()
            (source / 'secret').write_text('original')
            real_copy = migration.copy_tree
            def corrupt_copy(old, new):
                real_copy(old, new)
                (new / 'secret').write_text('corrupted')
            with patch.object(migration, 'copy_tree', side_effect=corrupt_copy):
                with self.assertRaises(RuntimeError):
                    migration.migrate_directories([(source, target)], True)
            self.assertTrue(source.exists())
            self.assertFalse(target.exists())
            self.assertEqual('original', (source / 'secret').read_text())

    def test_retry_after_publication_verifies_before_removing_the_old_tree(self):
        with tempfile.TemporaryDirectory() as root:
            source, target = Path(root) / 'old', Path(root) / 'new'
            source.mkdir()
            (source / 'started').write_text('resume')
            migration.copy_tree(source, target)
            migration.migrate_directories([(source, target)], True)
            self.assertFalse(source.exists())
            self.assertEqual('resume', (target / 'started').read_text())

    def test_repository_is_rewritten_and_old_files_are_removed_after_verification(self):
        with tempfile.TemporaryDirectory() as root:
            paths = tuple(Path(root) / name for name in ('old-key', 'old-list', 'new-key', 'new-list'))
            old_key, old_list, new_key, new_list = paths
            old_key.write_bytes(b'public-key-fixture')
            old_list.write_text(f'deb [signed-by={old_key}] https://deb.theforeman.org/ noble 5.0\n')
            migration.migrate_repository(paths=paths)
            self.assertFalse(new_key.exists())
            migration.migrate_repository(True, paths)
            self.assertFalse(old_key.exists())
            self.assertFalse(old_list.exists())
            self.assertEqual(b'public-key-fixture', new_key.read_bytes())
            self.assertIn(f'signed-by={new_key}', new_list.read_text())
            migration.migrate_repository(True, paths)

    def test_repository_conflict_preserves_all_existing_files(self):
        with tempfile.TemporaryDirectory() as root:
            paths = tuple(Path(root) / name for name in ('old-key', 'old-list', 'new-key', 'new-list'))
            old_key, old_list, new_key, new_list = paths
            old_key.write_bytes(b'old-key-fixture')
            old_list.write_text(f'deb [signed-by={old_key}] https://deb.theforeman.org/ noble 5.0\n')
            new_key.write_bytes(b'different-key-fixture')
            with self.assertRaises(RuntimeError):
                migration.migrate_repository(True, paths)
            self.assertEqual(b'old-key-fixture', old_key.read_bytes())
            self.assertTrue(old_list.exists())
            self.assertFalse(new_list.exists())


if __name__ == '__main__':
    unittest.main()
