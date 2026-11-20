import base64
import json
import re
from ansible.plugins.callback import CallbackBase

class CallbackModule(CallbackBase):
    CALLBACK_VERSION = 2.0
    CALLBACK_TYPE = 'stdout'
    CALLBACK_NAME = 'olympra_result'

    def v2_runner_on_failed(self, result, ignore_errors=False):
        action = getattr(result._task, 'action', '')
        if re.fullmatch(r'[A-Za-z0-9_.]+', action):
            self.last_failed_action = action

    def v2_runner_on_unreachable(self, result):
        self.last_failed_action = 'ssh'

    def v2_playbook_on_stats(self, stats):
        result = {'ok': 0, 'changed': 0, 'failed': 0, 'unreachable': 0, 'rebootRequired': False, 'hosts': sorted(stats.processed)}
        result['failedAction'] = getattr(self, 'last_failed_action', '')
        for host in stats.processed:
            summary = stats.summarize(host)
            result['ok'] += summary.get('ok', 0)
            result['changed'] += summary.get('changed', 0)
            result['failed'] += summary.get('failures', 0)
            result['unreachable'] += summary.get('unreachable', 0)
        for values in stats.custom.values():
            result['rebootRequired'] = result['rebootRequired'] or bool(values.get('olympra_reboot_required', False))
        self._display.display('OLYMPRA_RESULT='+base64.b64encode(json.dumps(result).encode()).decode())
