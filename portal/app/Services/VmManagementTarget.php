<?php

namespace App\Services;

use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\VmProvision;

class VmManagementTarget
{
    public function inspect(ManagedServer $server, bool $verifyGuestAgent = false): array
    {
        $settings = Setting::current()['proxmox'] ?? [];
        $cluster = hash('sha256', $settings['url'] ?? '');
        $api = new Proxmox($settings);
        if ($server->external_vmid !== null) {
            $vmid = $server->external_vmid;
            abort_unless($server->external_cluster === $cluster, 409, 'Proxmox-koppeling gewijzigd.');
            [$resource, $identity] = app(ExistingProxmoxVm::class)->read($api, $vmid);
            abort_unless(hash_equals($server->external_identity, $identity) && ($resource['status'] ?? '') === 'running',
                409, 'De bestaande VM is gewijzigd of staat uit.');
        } else {
            $row = VmProvision::where('server_id', $server->id)->where('state', 'succeeded')->firstOrFail();
            abort_unless($row->cluster_key === $cluster, 409, 'Proxmox-koppeling gewijzigd.');
            $vmid = $row->vmid;
            $resource = collect($api->resources())->first(fn ($item) => ($item['type'] ?? '') === 'qemu' && (int) ($item['vmid'] ?? 0) === $vmid);
            abort_unless($resource && empty($resource['template']) && ($resource['node'] ?? '') === $row->plan['node'] && ($resource['name'] ?? '') === $row->plan['name'] && ($resource['status'] ?? '') === 'running', 409, 'De VM ontbreekt, is verplaatst, gewijzigd of staat uit.');
        }
        $base = '/nodes/'.rawurlencode($resource['node']).'/qemu/'.$vmid;
        if (! $verifyGuestAgent) {
            return [$api, $base];
        }
        $key = $api->request('GET', $base.'/agent/file-read', ['file' => '/etc/ssh/ssh_host_ed25519_key.pub', 'count' => 4096]);
        $parts = preg_split('/\s+/', trim($key['content'] ?? ''));
        $knownFile = config('olympra.ssh_directory').'/known_hosts';
        abort_unless(is_file($knownFile) && count($parts) >= 2 && collect(file($knownFile, FILE_IGNORE_NEW_LINES))->contains(function ($line) use ($server, $parts): bool {
            $known = preg_split('/\s+/', trim($line));

            return count($known) >= 3 && $known[0] === $server->host && $known[1] === $parts[0] && $known[2] === $parts[1];
        }), 409, 'De VM-hostsleutel komt niet overeen met de geregistreerde VM.');

        return [$api, $base, $parts[0].' '.$parts[1]];
    }

    public function prepare(ManagedServer $server): void
    {
        [$api, $base] = $this->inspect($server, true);
        $script = app(GuestBootstrap::class)->automationScript();
        $process = $api->request('POST', $base.'/agent/exec', ['command' => ['/usr/bin/timeout', '90', '/bin/bash', '-s'], 'input-data' => $script]);
        $api->waitExec($base, (int) $process['pid'], 120);
    }
}
