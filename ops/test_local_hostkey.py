import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location("local_hostkey", pathlib.Path(__file__).with_name("update-local-hostkey.py"))
local_hostkey = importlib.util.module_from_spec(spec)
spec.loader.exec_module(local_hostkey)


class LocalHostkeyTest(unittest.TestCase):
    def test_refresh_preserves_guests_comments_and_other_aliases(self):
        content = "# trusted\n10.1.2.3 ssh-ed25519 GUEST\nremote,127.0.0.1 ssh-ed25519 OLD\nhost.docker.internal ssh-ed25519 OLD\n|1|hash|salt ssh-ed25519 HASHED\n"
        result = local_hostkey.merge_local_key(content, "ssh-ed25519 NEW local")
        self.assertIn("10.1.2.3 ssh-ed25519 GUEST\n", result)
        self.assertIn("remote ssh-ed25519 OLD\n", result)
        self.assertIn("# trusted\n", result)
        self.assertIn("|1|hash|salt ssh-ed25519 HASHED\n", result)
        self.assertEqual(1, result.count("host.docker.internal"))
        self.assertEqual(result, local_hostkey.merge_local_key(result, "ssh-ed25519 NEW local"))

    def test_invalid_key_cannot_add_an_extra_host(self):
        with self.assertRaises(ValueError):
            local_hostkey.merge_local_key("", "ssh-ed25519 NEW\nattacker ssh-ed25519 EXTRA")


if __name__ == "__main__":
    unittest.main()
