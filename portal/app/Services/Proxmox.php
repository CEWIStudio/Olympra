<?php

namespace App\Services;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

class Proxmox
{
    public function __construct(private array $settings) {}

    public function resources(): array
    {
        $resources = $this->request('GET', '/cluster/resources');
        abort_unless(is_array($resources), 502, 'Proxmox gaf geen geldige resourcelijst terug. Controleer de API-URL en eventuele reverse proxy.');

        return $resources;
    }

    public function nodeOptions(string $node): array
    {
        $base = '/nodes/'.rawurlencode($node);
        $storages = collect($this->request('GET', $base.'/storage'))->filter(fn ($row) => ! empty($row['active']) && ($row['enabled'] ?? 1) && in_array('images', explode(',', $row['content'] ?? ''), true))
            ->map(fn ($row) => ['storage' => $row['storage'], 'type' => $row['type'] ?? '', 'available' => isset($row['avail']) ? (int) $row['avail'] : null])->values();
        $bridges = collect($this->request('GET', $base.'/network'))->filter(fn ($row) => in_array($row['type'] ?? '', ['bridge', 'OVSBridge'], true) && ! empty($row['active']))
            ->map(fn ($row) => ['bridge' => $row['iface'], 'type' => $row['type'], 'vlanAware' => ! empty($row['bridge_vlan_aware'])])->values();

        return ['node' => $node, 'storages' => $storages, 'bridges' => $bridges];
    }

    public function assertNodeOptions(string $node, string $storage, string $bridge): void
    {
        $options = $this->nodeOptions($node);
        abort_unless($options['storages']->contains('storage', $storage), 422, 'De doelopslag is niet actief of ondersteunt geen VM-schijven op deze node. Kies opnieuw.');
        abort_unless($options['bridges']->contains('bridge', $bridge), 422, 'De netwerkbridge is niet actief op deze node. Kies opnieuw.');
    }

    public function request(string $method, string $path, array $data = []): mixed
    {
        return $this->sendRequest($method, $path, $data, false);
    }

    private function sendRequest(string $method, string $path, array $data, bool $allowTemporaryFailure): mixed
    {
        $config = $this->settings;
        abort_unless(! empty($config['url']) && ! empty($config['tokenId']) && ! empty($config['tokenSecret']), 422, 'Configureer eerst de Proxmox-koppeling.');
        $client = $this->client();
        $url = rtrim($config['url'], '/').'/api2/json'.$path;
        try {
            $response = $client->send($method, $url, in_array($method, ['GET', 'DELETE'], true)
                ? ['query' => $data]
                : ['json' => (object) $data]);
        } catch (ConnectionException $error) {
            $cause = $error->getPrevious();
            if ($allowTemporaryFailure && $cause instanceof ConnectException && in_array($cause->getHandlerContext()['errno'] ?? null, [7, 28, 52, 56], true)) {
                return null;
            }
            $this->connectionFailure($error);
        }
        if ($allowTemporaryFailure && in_array($response->status(), [500, 502, 503, 504], true)) {
            return null;
        }
        abort_if($method === 'DELETE' && in_array($response->status(), [400, 401, 403], true), 422, 'Proxmox heeft het verwijderverzoek geweigerd. Controleer de VM en API-rechten.');
        abort_if($response->status() === 401, 502, 'Proxmox weigert het API-token (HTTP 401). Controleer token-ID en opgeslagen secret.');
        abort_if($response->status() === 403, 502, 'Proxmox weigert toegang (HTTP 403). Controleer de ACL en privilege separation van het API-token.');
        abort_unless($response->successful(), 502, 'Proxmox-actie mislukt (HTTP '.$response->status().'). Controleer TLS, token en rechten.');

        return $response->json('data');
    }

    private function client(): PendingRequest
    {
        $config = $this->settings;
        $client = Http::withHeaders(['Authorization' => 'PVEAPIToken='.$config['tokenId'].'='.$config['tokenSecret']])->timeout(25)->withoutRedirecting();
        if (! empty($config['caFile'])) {
            abort_unless(preg_match('/^[a-f0-9]{64}\.pem$/D', $config['caFile']), 422, 'Ongeldige Proxmox-CA-configuratie. Upload de CA opnieuw.');
            $path = config('olympra.proxmox_ca_directory').DIRECTORY_SEPARATOR.$config['caFile'];
            abort_unless(is_file($path) && ! is_link($path), 422, 'Het opgeslagen Proxmox-CA-bestand ontbreekt. Upload de CA opnieuw.');
            $client = $client->withOptions(['verify' => $path]);
        }

        return $client;
    }

    private function connectionFailure(ConnectionException $error): never
    {
        $detail = strtolower($error->getMessage());
        if (str_contains($detail, 'curl error 60') || str_contains($detail, 'certificate')) {
            abort(502, 'TLS-certificaatcontrole voor Proxmox mislukt. Upload de publieke Proxmox-CA bij de Proxmox-instellingen en gebruik een API-hostnaam of IP-adres dat in het certificaat staat. TLS-verificatie blijft ingeschakeld.');
        }
        if (str_contains($detail, 'curl error 28') || str_contains($detail, 'timed out')) {
            abort(504, 'Proxmox antwoordt niet binnen 25 seconden. Controleer bereikbaarheid, firewall en poort 8006 vanaf de Olympra-server.');
        }
        if (str_contains($detail, 'curl error 6:') || str_contains($detail, 'could not resolve')) {
            abort(502, 'De Proxmox-hostnaam kan niet worden opgezocht vanuit Olympra. Controleer de API-URL en DNS.');
        }
        abort(502, 'Geen verbinding met Proxmox mogelijk. Controleer de API-URL, poort 8006, firewall en TLS-configuratie vanaf de Olympra-server.');
    }

    public function waitTask(string $node, string $upid, int $timeout = 300): void
    {
        abort_unless(str_starts_with($upid, 'UPID:'), 502);
        $deadline = microtime(true) + $timeout;
        do {
            $status = $this->request('GET', '/nodes/'.rawurlencode($node).'/tasks/'.rawurlencode($upid).'/status');
            if (($status['status'] ?? '') === 'stopped') {
                abort_unless(($status['exitstatus'] ?? '') === 'OK', 502, 'Proxmox-taak is mislukt.');

                return;
            }
            abort_if(microtime(true) >= $deadline, 504, 'Proxmox-taak duurt te lang.');
            sleep(2);
        } while (true);
    }

    public function waitAgent(string $base, int $timeout = 180): void
    {
        $deadline = microtime(true) + $timeout;
        do {
            try {
                $this->request('POST', $base.'/agent/ping');

                return;
            } catch (\Throwable) {
                abort_if(microtime(true) >= $deadline, 504, 'QEMU Guest Agent niet bereikbaar.');
                sleep(3);
            }
        } while (true);
    }

    public function bootstrapGuest(string $base, string $script): void
    {
        $launcher = file_get_contents(resource_path('provisioning/start-bootstrap.sh'));
        abort_unless(is_string($launcher) && $launcher !== '', 503, 'Bootstrapstarter ontbreekt.');
        $attempt = bin2hex(random_bytes(16));
        $file = '/run/olympra-bootstrap/'.$attempt.'/status';
        $deadline = microtime(true) + 650;
        $unavailable = 0;

        // A restart loses the QGA PID. Never resubmit the launch on an ambiguous response.
        $this->sendRequest('POST', $base.'/agent/exec', [
            'command' => ['/bin/bash', '-c', $launcher, 'olympra-bootstrap', $attempt],
            'input-data' => $script,
        ], true);
        do {
            $data = $this->sendRequest('GET', $base.'/agent/file-read', ['file' => $file, 'count' => 64], true);
            if ($data === null) {
                abort_if(++$unavailable >= 20, 504, 'Bootstrapstatus onbereikbaar. Controleer de Guest Agent en systemd op de gast.');
            } else {
                $unavailable = 0;
                $status = trim((string) ($data['content'] ?? ''));
                if ($status === 'exit:0') {
                    return;
                }
                if (preg_match('/^exit:([0-9]{1,3})$/D', $status, $match)) {
                    abort(502, match ($match[1]) {
                        '124' => 'Bootstrap overschreed de tijdslimiet van 600 seconden.',
                        '125' => 'Bootstrap kon niet starten. Controleer of olympra-bootstrap.service al draait.',
                        default => 'Bootstrap op de gast gestopt met exitcode '.$match[1].'.',
                    });
                }
                abort_unless($status === 'running', 502, 'Ongeldige bootstrapstatus op de gast.');
            }
            Sleep::sleep(3);
        } while (microtime(true) < $deadline);

        abort(504, 'Geen eindstatus ontvangen van olympra-bootstrap.service.');
    }

    public function waitExec(string $base, int $pid, int $timeout = 650, ?string $failureMessage = null): array
    {
        $deadline = microtime(true) + $timeout;
        do {
            $status = $this->request('GET', $base.'/agent/exec-status', ['pid' => $pid]);
            if (! empty($status['exited'])) {
                abort_unless(isset($status['exitcode']) && $status['exitcode'] === 0, 502,
                    $failureMessage ?? 'Gastconfiguratie mislukt; controleer /var/log/olympra-bootstrap.log op de gast.');

                return $status;
            }
            abort_if(microtime(true) >= $deadline, 504, 'Gastconfiguratie duurt te lang.');
            sleep(3);
        } while (true);
    }
}
