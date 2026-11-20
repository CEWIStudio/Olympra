<?php

namespace App\Services;

use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\VmProvision;

class VmManagementTarget
{
    public function inspect(ManagedServer $server, bool $verifyGuestAgent = false): array
    {
        $row = VmProvision::where('server_id', $server->id)->where('state', 'succeeded')->firstOrFail();
        $settings = Setting::current()['proxmox'] ?? [];
        abort_unless(hash('sha256', $settings['url'] ?? '') === $row->cluster_key, 409, 'Proxmox-koppeling gewijzigd.');
        $api = new Proxmox($settings);
        $resource = collect($api->resources())->first(fn ($item) => ($item['type'] ?? '') === 'qemu' && (int) ($item['vmid'] ?? 0) === $row->vmid);
        abort_unless($resource && empty($resource['template']) && ($resource['node'] ?? '') === $row->plan['node'] && ($resource['name'] ?? '') === $row->plan['name'] && ($resource['status'] ?? '') === 'running', 409, 'De VM ontbreekt, is verplaatst, gewijzigd of staat uit.');
        $base = '/nodes/'.rawurlencode($resource['node']).'/qemu/'.$row->vmid;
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

        return [$api, $base];
    }

    public function prepare(ManagedServer $server): void
    {
        [$api, $base] = $this->inspect($server, true);
        $script = app(GuestBootstrap::class)->automationScript();
        $process = $api->request('POST', $base.'/agent/exec', ['command' => ['/usr/bin/timeout', '90', '/bin/bash', '-s'], 'input-data' => $script]);
        $api->waitExec($base, (int) $process['pid'], 120);
    }
}
