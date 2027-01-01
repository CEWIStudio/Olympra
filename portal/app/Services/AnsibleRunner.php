<?php

namespace App\Services;

use App\Models\ManagedServer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class AnsibleRunner
{
    public function run(ManagedServer $server, string $action, array $source, array $profile = [], bool $reboot = false): array
    {
        abort_unless(in_array($action, ['prepare', 'access', 'software', 'update', 'coolify'], true), 422);
        abort_unless(filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $server->port === 22, 422, 'Ansible vereist een geregistreerd VM-IP op poort 22.');
        $root = config('olympra.ansible_runs_directory');
        if (! is_dir($root)) {
            mkdir($root, 0700, true);
        }
        abort_if(is_link($root), 503, 'Ongeldige Ansible-werkmap.');
        $directory = $root.'/'.Str::uuid();
        mkdir($directory, 0700);
        try {
            $ssh = config('olympra.ssh_directory');
            abort_unless(is_file($ssh.'/ansible_ed25519') && is_file($ssh.'/known_hosts'), 503, 'De Ansible-sleutel of known_hosts ontbreekt.');
            $grants = app(AutomaticSshAccess::class)->grants($server);
            $variables = ['olympra_paths' => $profile['paths'] ?? app(VmLayout::class)->forServer($server), 'olympra_coolify_public_key' => $action === 'coolify' ? trim(file_get_contents($ssh.'/coolify_ed25519.pub')) : '', 'olympra_users' => app(PersonalSshKeys::class)->accounts($grants),
                'olympra_packages' => $profile['packages'] ?? [], 'olympra_zabbix' => $profile['zabbix'] ?? ['enabled' => false],
                'olympra_local_profile_helper' => resource_path('provisioning/local-profile.py'),
                'olympra_stack_volume_helper' => resource_path('provisioning/stack-volumes.py'), 'olympra_reboot_allowed' => $reboot];
            $this->write($directory.'/vars.json', json_encode($variables, JSON_THROW_ON_ERROR));
            $inventory = ['all' => ['children' => ['managed' => ['hosts' => ['olympra_target' => [
                'ansible_host' => $server->host, 'ansible_port' => 22, 'ansible_user' => 'olympra-automation',
                'ansible_python_interpreter' => '/usr/bin/python3', 'ansible_ssh_private_key_file' => $ssh.'/ansible_ed25519',
                'ansible_ssh_common_args' => '-o StrictHostKeyChecking=yes -o UserKnownHostsFile='.escapeshellarg($ssh.'/known_hosts').' -o IdentitiesOnly=yes -o PasswordAuthentication=no -o KbdInteractiveAuthentication=no -o BatchMode=yes',
            ]]]]]];
            $this->write($directory.'/inventory.json', json_encode($inventory, JSON_THROW_ON_ERROR));
            $this->write($directory.'/ansible.cfg', "[defaults]\nhost_key_checking=True\nretry_files_enabled=False\nstdout_callback=olympra_result\ninterpreter_python=auto_silent\n[ssh_connection]\npipelining=True\n");
            $playbook = app(PlaybookSource::class)->materialize($source, $directory);
            $environment = [
                'ANSIBLE_CONFIG' => $directory.'/ansible.cfg',
                'ANSIBLE_CALLBACK_PLUGINS' => config('olympra.ansible_directory').'/callback_plugins',
                'ANSIBLE_STDOUT_CALLBACK' => 'olympra_result', 'ANSIBLE_LOAD_CALLBACK_PLUGINS' => '1',
                'ANSIBLE_NOCOLOR' => '1', 'ANSIBLE_LOCAL_TEMP' => $directory.'/tmp', 'ANSIBLE_HOST_KEY_CHECKING' => 'True',
            ];
            $bytes = 0;
            $process = Process::path($directory)->env($environment)->timeout($action === 'update' ? 1200 : 900)
                ->run([config('olympra.ansible_binary'), '-i', $directory.'/inventory.json', $playbook,
                    '--extra-vars', '@'.$directory.'/vars.json', '--forks', '1'], function ($type, $output) use (&$bytes): void {
                        $bytes += strlen($output);
                        abort_if($bytes > 1048576, 502, 'Ansible gaf te veel uitvoer.');
                    });
            $output = $process->output();
            $result = null;
            if (preg_match('/^OLYMPRA_RESULT=([A-Za-z0-9+\/=]+)$/m', $output, $match)) {
                $result = json_decode(base64_decode($match[1]), true);
            }
            $failedAction = is_array($result) && preg_match('/^[A-Za-z0-9_.]{1,100}$/D', $result['failedAction'] ?? '') ? ' Module: '.$result['failedAction'].'.' : '';
            abort_unless($process->successful() && is_array($result) && ($result['hosts'] ?? []) === ['olympra_target'] && ($result['ok'] ?? 0) > 0 && empty($result['failed']) && empty($result['unreachable']), 502, 'Ansible-uitvoering mislukt. Controleer SSH, sudo, pakketrepositories en het gekozen GitLab-playbook. Er is geen automatische herhaling.'.$failedAction);

            return ['ok' => (int) ($result['ok'] ?? 0), 'changed' => (int) ($result['changed'] ?? 0),
                'rebootRequired' => (bool) ($result['rebootRequired'] ?? false), 'commit' => $source['commit'], 'source' => $source['source']];
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function write(string $path, string $content): void
    {
        abort_if(file_put_contents($path, $content) === false, 503, 'Ansible-werkbestand schrijven mislukt.');
        chmod($path, 0600);
    }
}
