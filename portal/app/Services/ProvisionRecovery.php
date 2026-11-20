<?php

namespace App\Services;

use App\Models\VmProvision;

class ProvisionRecovery
{
    public function inspect(Proxmox $api, VmProvision $row): array
    {
        $resource = collect($api->resources())->first(fn ($item) => ($item['type'] ?? '') === 'qemu' && (int) ($item['vmid'] ?? 0) === $row->vmid);
        abort_unless($resource && empty($resource['template']) && ($resource['node'] ?? '') === $row->plan['node'] && ($resource['name'] ?? '') === $row->plan['name'] && ($resource['status'] ?? '') === 'running', 409, 'Start de oorspronkelijke VM op de oorspronkelijke node; naam en node moeten overeenkomen.');
        $base = '/nodes/'.rawurlencode($resource['node']).'/qemu/'.$row->vmid;
        $config = $api->request('GET', $base.'/config');
        abort_unless(($config['ciuser'] ?? '') === 'olympra-bootstrap' && ! empty($config['smbios1']) && ! empty($config['net0']), 409, 'De oorspronkelijke Olympra-configuratie of VM-identiteit ontbreekt.');
        $api->request('POST', $base.'/agent/ping');
        $key = $api->request('GET', $base.'/agent/file-read', ['file' => '/etc/ssh/ssh_host_ed25519_key.pub', 'count' => 4096]);
        $key = trim($key['content'] ?? '');
        abort_unless(preg_match('/^ssh-ed25519 [A-Za-z0-9+\/=]+(?: [^\r\n]*)?$/D', $key), 409, 'Geen geldige SSH-hostsleutel ontvangen.');

        return [$base, $config, hash('sha256', json_encode([$config['smbios1'], $config['net0'], $key], JSON_THROW_ON_ERROR))];
    }
}
