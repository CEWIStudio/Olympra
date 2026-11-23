<?php

namespace App\Services;

class OpenTofuConfiguration
{
    public const VERSION = '1.13.9';

    public const PROVIDER = '0.123.0';

    public function initial(array $plan, array $template, string $uuid, string $publicKey): array
    {
        $disks = array_filter($template, fn ($value, $key) => preg_match('/^(scsi|virtio|sata)\d+$/D', $key) && is_string($value) && ! str_contains($value, 'media=cdrom') && ! str_contains($value, 'cloudinit'), ARRAY_FILTER_USE_BOTH);
        abort_unless(count($disks) === 1, 422, 'OpenTofu vereist een cloud-init-template met één systeemschijf.');
        $interface = array_key_first($disks);
        abort_unless(preg_match('/(?:^|,)size=([0-9.]+)([GMT])(?:,|$)/', $disks[$interface], $match), 422, 'De template-schijfgrootte ontbreekt.');
        $size = (float) $match[1] * match ($match[2]) {
            'M' => 1 / 1024, 'T' => 1024, default => 1
        };
        $diskGiB = (int) ($plan['diskGiB'] ?? ceil($size));
        abort_unless($diskGiB >= $size && $diskGiB <= 2048, 422, 'De systeemschijf mag alleen worden vergroot, tot maximaal 2048 GiB.');
        abort_unless(($template['bios'] ?? 'seabios') === 'seabios' && empty($template['efidisk0']) && empty($template['tpmstate0']), 422, 'Gebruik een BIOS-cloud-init-template zonder EFI/TPM-schijven.');

        return ['name' => $plan['name'], 'description' => $plan['displayName'] ?? null,
            'node' => $plan['node'], 'sourceNode' => $plan['sourceNode'], 'template' => (int) $plan['template'],
            'vmid' => (int) $plan['vmid'], 'storage' => $plan['storage'], 'pool' => $plan['pool'] ?? null,
            'cores' => (int) $plan['cores'], 'memory' => (int) $plan['memory'], 'diskGiB' => $diskGiB, 'diskInterface' => $interface,
            'scsiHardware' => $template['scsihw'] ?? 'virtio-scsi-pci', 'cpuType' => explode(',', $template['cpu'] ?? 'qemu64')[0],
            'mac' => strtoupper('02:'.implode(':', str_split(substr(hash('sha256', $uuid), 0, 10), 2))), 'bridge' => $plan['bridge'], 'vlan' => empty($plan['vlan']) ? null : (int) $plan['vlan'],
            'ipv4' => $plan['ipv4'] ?? null, 'gateway' => $plan['gateway'] ?? null, 'started' => true, 'uuid' => $uuid, 'publicKey' => trim($publicKey)];
    }

    public function document(array $desired): array
    {
        $vm = ['name' => $desired['name'], 'node_name' => $desired['node'], 'vm_id' => $desired['vmid'],
            'clone' => ['vm_id' => $desired['template'], 'node_name' => $desired['sourceNode'], 'datastore_id' => $desired['storage'], 'full' => true, 'retries' => 1],
            'cpu' => ['cores' => $desired['cores'], 'type' => $desired['cpuType']], 'memory' => ['dedicated' => $desired['memory']],
            'disk' => [['interface' => $desired['diskInterface'], 'datastore_id' => $desired['storage'], 'size' => $desired['diskGiB']]],
            'network_device' => [['bridge' => $desired['bridge'], 'model' => 'virtio', 'vlan_id' => $desired['vlan'] ?? 0,
                'enabled' => true, 'disconnected' => false, 'firewall' => false, 'mac_address' => $desired['mac'],
                'mtu' => 0, 'queues' => 0, 'rate_limit' => 0, 'trunks' => '']],
            'initialization' => ['datastore_id' => $desired['storage'], 'ip_config' => [['ipv4' => ['address' => $desired['ipv4'] ?: 'dhcp', ...($desired['ipv4'] ? ['gateway' => $desired['gateway']] : [])]]],
                'user_account' => ['username' => 'olympra-bootstrap', 'keys' => [$desired['publicKey']]]],
            'agent' => ['enabled' => true, 'timeout' => '2m'], 'smbios' => ['uuid' => $desired['uuid']],
            'scsi_hardware' => $desired['scsiHardware'], 'started' => $desired['started'], 'on_boot' => true,
            'reboot_after_update' => false, 'protection' => true, 'stop_on_destroy' => false,
            'timeout_clone' => 360, 'timeout_create' => 600, 'timeout_start_vm' => 120, 'timeout_shutdown_vm' => 120,
            'lifecycle' => ['prevent_destroy' => true]];
        if (! empty($desired['pool'])) {
            $vm['pool_id'] = $desired['pool'];
        }
        if (isset($desired['description'])) {
            $vm['description'] = $desired['description'];
        }

        return $this->literals(['terraform' => ['required_version' => '= '.self::VERSION,
            'required_providers' => ['proxmox' => ['source' => 'registry.opentofu.org/bpg/proxmox', 'version' => '= '.self::PROVIDER]],
            'encryption' => ['state' => ['enforced' => true], 'plan' => ['enforced' => true]]],
            'provider' => ['proxmox' => ['insecure' => false]], 'resource' => ['proxmox_virtual_environment_vm' => ['managed' => $vm]]]);
    }

    private function literals(array $values): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = is_array($value) ? $this->literals($value) : (is_string($value) ? str_replace(['${', '%{'], ['$${', '%%{'], $value) : $value);
        }

        return $values;
    }

    public function summary(array $plan, bool $creating): array
    {
        abort_unless(in_array($plan['format_version'] ?? '', ['1.0', '1.2'], true), 502, 'Onbekend OpenTofu-planformaat.');
        abort_if(! empty($plan['errored']) || ($plan['complete'] ?? true) === false || ! empty($plan['deferred_changes']), 409, 'OpenTofu-plan is niet volledig.');
        $summary = [];
        foreach ($plan['resource_changes'] ?? [] as $change) {
            abort_unless(($change['address'] ?? '') === 'proxmox_virtual_environment_vm.managed' && ($change['mode'] ?? '') === 'managed', 409, 'Onverwachte resource in OpenTofu-plan.');
            $actions = $change['change']['actions'] ?? [];
            abort_unless(in_array($actions, $creating ? [['create']] : [['update'], ['no-op']], true), 409, 'OpenTofu wil een VM verwijderen, vervangen of opnieuw aanmaken. Dit is geblokkeerd.');
            if ($actions === ['no-op']) {
                continue;
            }
            $before = $change['change']['before'] ?? [];
            $after = $change['change']['after'] ?? [];
            if (! $creating) {
                abort_unless(($after['disk'][0]['size'] ?? 0) >= ($before['disk'][0]['size'] ?? 0), 409, 'Een schijf verkleinen is geblokkeerd.');
                foreach (['cpu' => 'cores', 'memory' => 'dedicated', 'disk' => 'size'] as $block => $allowed) {
                    $oldBlock = $before[$block] ?? [];
                    $newBlock = $after[$block] ?? [];
                    abort_unless(count($oldBlock) === 1 && count($newBlock) === 1, 409, 'Onverwachte hardware-indeling in OpenTofu-plan.');
                    unset($oldBlock[0][$allowed], $newBlock[0][$allowed]);
                    abort_unless($oldBlock === $newBlock, 409, 'Aanvullende hardwarewijziging geblokkeerd. Alleen cores, RAM en schijfgrootte mogen wijzigen.');
                }
                foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
                    if (in_array($key, ['cpu', 'memory', 'disk', 'started', 'ipv4_addresses', 'ipv6_addresses', 'mac_addresses', 'network_interface_names'], true)) {
                        continue;
                    }
                    abort_unless(($before[$key] ?? null) === ($after[$key] ?? null), 409, 'OpenTofu ziet aanvullende configuratiewijzigingen. Controleer eerst de VM-configuratie.');
                }
            }
            foreach (['cores' => 'cpu.0.cores', 'memory' => 'memory.0.dedicated', 'diskGiB' => 'disk.0.size', 'started' => 'started'] as $label => $path) {
                $old = data_get($before, $path);
                $new = data_get($after, $path);
                if ($old !== $new) {
                    $summary[] = ['field' => $label, 'before' => $old, 'after' => $new];
                }
            }
        }
        abort_unless(count($plan['resource_changes'] ?? []) === 1, 409, 'Het plan moet precies één VM bevatten.');

        return ['action' => $creating ? 'create' : ($summary ? 'update' : 'no-op'), 'changes' => $summary];
    }
}
