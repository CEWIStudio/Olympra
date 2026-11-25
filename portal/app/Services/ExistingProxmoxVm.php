<?php

namespace App\Services;

class ExistingProxmoxVm
{
    public function read(Proxmox $api, int $vmid): array
    {
        $vm = collect($api->resources())->first(fn ($row) => ($row['type'] ?? '') === 'qemu'
            && (int) ($row['vmid'] ?? 0) === $vmid && empty($row['template']));
        abort_unless($vm && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,62}$/D', $vm['node'] ?? ''), 409, 'Deze Proxmox-VM is niet beschikbaar.');
        $config = $api->request('GET', '/nodes/'.rawurlencode($vm['node']).'/qemu/'.$vmid.'/config');
        preg_match('/(?:^|,)uuid=([a-f0-9-]{36})(?:,|$)/i', $config['smbios1'] ?? '', $uuid);
        $generation = $config['vmgenid'] ?? '';
        $identity = $uuid[1] ?? $generation;
        abort_unless($identity !== '00000000-0000-0000-0000-000000000000'
            && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $identity),
            409, 'Proxmox geeft geen stabiele identiteit voor deze VM terug.');

        return [$vm, hash('sha256', strtolower($identity))];
    }
}
