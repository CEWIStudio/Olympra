<?php

namespace App\Services;

use App\Models\ManagedServer;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

class InstallRoutingEdge
{
    public function install(ManagedServer $server, array $input, RoutingTransport $transport, ?array $existing = null): array
    {
        $settings = Setting::current()['proxmox'] ?? [];
        abort_unless($server->external_vmid && ! $server->retiring_at && $server->port === 22
            && $server->external_cluster === hash('sha256', $settings['url'] ?? ''),
            422, 'Kies een via Proxmox geregistreerde Traefik-VM met SSH op poort 22.');
        $api = new Proxmox($settings);
        [$guest, $identity] = app(ExistingProxmoxVm::class)->read($api, $server->external_vmid);
        abort_unless($server->external_identity === $identity && ($guest['status'] ?? '') === 'running',
            409, 'De geregistreerde Traefik-VM is gestopt of haar identiteit is gewijzigd.');
        $base = '/nodes/'.rawurlencode($guest['node']).'/qemu/'.$server->external_vmid;
        $interfaces = $api->request('GET', $base.'/agent/network-get-interfaces');
        $addresses = collect($interfaces['result'] ?? [])->flatMap(fn ($interface) => $interface['ip-addresses'] ?? []);
        abort_unless($addresses->contains('ip-address', $server->host), 409, 'Het geregistreerde adres is niet aanwezig op de Traefik-VM.');
        $file = $api->request('GET', $base.'/agent/file-read', ['file' => '/etc/ssh/ssh_host_ed25519_key.pub', 'count' => 4096]);
        abort_unless(preg_match('/^(ssh-ed25519 [A-Za-z0-9+\/]{40,200}={0,3})(?: [^\r\n]*)?$/D', trim($file['content'] ?? ''), $key),
            502, 'De Guest Agent gaf geen geldige publieke SSH-hostsleutel terug.');
        abort_if($existing && ($existing['host'] !== $server->host || ! hash_equals($existing['hostKey'], $key[1])),
            409, 'Het opgeslagen LAN-adres of de SSH-hostsleutel van Traefik is gewijzigd.');
        $backends = ManagedServer::query()->whereNull('retiring_at')->get()
            ->filter(fn (ManagedServer $candidate) => ($candidate->coolify['state'] ?? '') === 'ready'
                && ($candidate->coolify['host'] ?? '') === $candidate->host
                && filter_var($candidate->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
            ->pluck('host')->unique()->values()->all();
        abort_unless($backends && count($backends) <= 100, 422, 'Koppel eerst minimaal één deployment-VM aan Coolify.');
        $helper = resource_path('provisioning/traefik-routing.py');
        $helper = is_file($helper) ? $helper : base_path('../ops/traefik-routing.py');
        $options = [
            'hub' => $input['hub'], 'edgeHost' => $server->host, 'traefikPort' => $input['traefikPort'],
            'baseDomain' => $input['baseDomain'], 'backends' => $backends,
            'expectedEntryPoint' => $existing['entryPoint'] ?? null,
            'createDirectory' => (bool) ($input['createDirectory'] ?? false),
            'key' => Cache::lock('routing-key', 30)->block(2, fn () => $transport->createKey()),
            'helper' => base64_encode($this->read($helper)),
            'client' => base64_encode($this->read(resource_path('provisioning/routing-edge-client.py'))),
        ];
        $script = "import base64, json\nEDGE_OPTIONS = json.loads(base64.b64decode('"
            .base64_encode(json_encode($options, JSON_THROW_ON_ERROR))."'))\n"
            .$this->read(resource_path('provisioning/routing-edge-install.py'));
        $timeout = $options['createDirectory'] ? 100 : 35;
        $job = $api->request('POST', $base.'/agent/exec', [
            'command' => ['/usr/bin/timeout', (string) $timeout, '/usr/bin/python3', '-'], 'input-data' => $script,
        ]);
        abort_unless(is_numeric($job['pid'] ?? null), 502, 'Proxmox heeft de helperinstallatie niet bevestigd.');
        $status = $api->waitExec($base, (int) $job['pid'], $timeout + 3,
            'Installatie op de Traefik-VM mislukt. Controleer het entrypoint, de Compose-configuratie en de status van Traefik. Zonder file provider moet het aanmaken van de bewaakte map zijn aangevinkt.');
        $result = json_decode($status['out-data'] ?? '', true);
        abort_unless(is_array($result) && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,39}$/D', $result['entryPoint'] ?? '')
            && ($result['internalEntryPoint'] ?? null) === 'olympra-internal', 502, 'Traefik gaf geen bevestigde entrypoint terug.');
        $values = [
            'host' => $server->host, 'port' => 22, 'hostKey' => $key[1], 'baseDomain' => $input['baseDomain'],
            'entryPoint' => $result['entryPoint'], 'internalEntryPoint' => $result['internalEntryPoint'], 'internalPort' => 8089,
            'internalScheme' => 'http', 'externalOnly' => true, 'externalPort' => (int) $input['traefikPort'], 'enabled' => false, 'allowExternal' => true,
            'proxmoxServerId' => $server->id, 'cloudflareReady' => false, 'cloudflare' => null,
        ];
        $ping = $transport->send($values, ['action' => 'ping']);
        abort_unless(($ping['baseDomain'] ?? '') === $values['baseDomain'] && ($ping['entryPoint'] ?? '') === $values['entryPoint']
            && ($ping['internalEntryPoint'] ?? '') === $values['internalEntryPoint'] && ($ping['protocol'] ?? null) === 1,
            502, 'De geïnstalleerde routehelper bevestigt de Traefik-instellingen niet.');

        if (is_string($result['composeOverride'] ?? null) && preg_match('~^/[A-Za-z0-9._/-]{1,500}$~D', $result['composeOverride'])) {
            $values['composeOverride'] = $result['composeOverride'];
            $values['composeOverrideAutoLoad'] = ($result['composeOverrideAutoLoad'] ?? false) === true;
        }

        return array_replace($existing ?? [], $values, $existing ? array_intersect_key($existing, array_flip(['enabled', 'allowExternal', 'cloudflareReady', 'cloudflare'])) : []);
    }

    private function read(string $path): string
    {
        abort_unless(is_file($path) && is_readable($path), 503, 'De Traefik-helper ontbreekt in het Olympra-installatiepakket.');

        return file_get_contents($path);
    }
}
