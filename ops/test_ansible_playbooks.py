import base64
import importlib.util
import io
import json
from pathlib import Path
import sys
import types
import unittest
from unittest.mock import patch
try:
    import yaml
    from jinja2 import Environment
except ModuleNotFoundError as error:
    raise unittest.SkipTest(f'Ansible playbook checks need PyYAML and Jinja2: {error.name}') from error

ROOT = Path(__file__).resolve().parents[1]

class AnsiblePlaybooksTests(unittest.TestCase):
    def test_all_playbooks_and_templates_parse(self):
        for path in (ROOT / 'ansible').rglob('*.yml'):
            yaml.compose(path.read_text(encoding='utf-8-sig'))
        for path in (ROOT / 'ansible').rglob('*.j2'):
            Environment().parse(path.read_text(encoding='utf-8-sig'))
        for name in ['managed-access.yml', 'managed-software.yml', 'update.yml', 'connection.yml']:
            play = yaml.safe_load((ROOT / 'ansible' / name).read_text(encoding='utf-8-sig'))[0]
            self.assertEqual('managed', play['hosts'])
            self.assertTrue(play['become'])

    def test_safe_update_does_not_reboot_without_explicit_choice(self):
        play = yaml.safe_load((ROOT / 'ansible/update.yml').read_text(encoding='utf-8-sig'))[0]
        reboot = next(task for task in play['tasks'] if 'ansible.builtin.reboot' in task)
        self.assertIn('olympra_reboot_allowed', reboot['when'])
        apt = next(task for task in play['tasks'] if 'ansible.builtin.apt' in task)
        self.assertEqual('safe', apt['ansible.builtin.apt']['upgrade'])

    def test_ssh_revocations_precede_grants_and_markers_are_read_again(self):
        play = yaml.safe_load((ROOT / 'ansible/managed-access.yml').read_text(encoding='utf-8-sig'))[0]
        tasks = play['tasks']
        included = [task['ansible.builtin.include_tasks'] for task in tasks if 'ansible.builtin.include_tasks' in task]
        self.assertEqual(['tasks/revoke-user.yml', 'tasks/personal-user.yml'], included)
        self.assertEqual('olympra_markers', tasks[-3]['register'])

    def test_callback_outputs_only_summary_not_module_secrets(self):
        callback = types.ModuleType('ansible.plugins.callback')
        callback.CallbackBase = object
        with patch.dict(sys.modules, {'ansible': types.ModuleType('ansible'), 'ansible.plugins': types.ModuleType('ansible.plugins'), 'ansible.plugins.callback': callback}):
            spec = importlib.util.spec_from_file_location('olympra_result', ROOT / 'ansible/callback_plugins/olympra_result.py')
            module = importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
        output = []
        plugin = module.CallbackModule()
        plugin._display = types.SimpleNamespace(display=output.append)
        stats = types.SimpleNamespace(processed={'olympra_target': 1}, custom={'_run': {'olympra_reboot_required': True, 'psk': 'SECRET-FIXTURE'}}, summarize=lambda host: {'ok': 5,'changed': 2,'failures': 0,'unreachable': 0, 'stdout': 'SECRET-FIXTURE'})
        plugin.v2_playbook_on_stats(stats)
        data=json.loads(base64.b64decode(output[0].split('=',1)[1]))
        self.assertEqual(2,data['changed']);self.assertTrue(data['rebootRequired'])
        self.assertEqual(['olympra_target'],data['hosts'])
        self.assertNotIn('SECRET-FIXTURE',json.dumps(data))

if __name__ == '__main__': unittest.main()
