<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class CloudflareRouting
{
    public function verifyHostname(array $input, array $settings): array
    {
        $hostname = $input['hostname'];
        $zone = $this->request($input, 'GET', '/zones/'.$input['zoneId']);
        $zoneName = $zone['name'] ?? '';
        abort_unless(($zone['account']['id'] ?? '') === $input['accountId'] && ($zone['status'] ?? '') === 'active'
            && $zoneName !== '' && str_ends_with($hostname, '.'.$zoneName)
            && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.'.preg_quote($settings['baseDomain'], '/').'$/D', $hostname),
            422, 'Kies een subdomein binnen de opgeslagen routingbasis en actieve zone.');
        $snapshot = $this->request($input, 'GET', '/accounts/'.$input['accountId'].'/cfd_tunnel/'.$input['tunnelId'].'/configurations');
        $config = $snapshot['config'] ?? [];
        abort_unless(($snapshot['source'] ?? '') === 'cloudflare' && is_array($config['ingress'] ?? null), 422, 'Gebruik een via Cloudflare beheerde tunnel.');
        abort_if(! empty($config['originRequest']['httpHostHeader']) || ! empty($config['originRequest']['noTLSVerify']), 409, 'De globale tunnelinstellingen wijzigen de Host-header of TLS-controle.');
        $rule = array_find($config['ingress'], function (array $candidate) use ($hostname): bool {
            $host = strtolower($candidate['hostname'] ?? '');

            return $host === '' || $host === '*' || $host === $hostname || (str_starts_with($host, '*.') && str_ends_with($hostname, substr($host, 1)));
        });
        abort_unless(($rule['hostname'] ?? '') === $hostname && ($rule['service'] ?? '') === $input['service']
            && empty($rule['path']) && empty($rule['originRequest']['httpHostHeader']) && empty($rule['originRequest']['noTLSVerify']),
            409, 'De eerste passende tunnelregel moet het hele hostname naar de opgegeven Traefik-service sturen met behoud van Host.');
        $records = $this->request($input, 'GET', '/zones/'.$input['zoneId'].'/dns_records', ['name' => $hostname, 'per_page' => 100]);
        abort_unless(count($records) === 1 && ($records[0]['name'] ?? '') === $hostname && ($records[0]['type'] ?? '') === 'CNAME'
            && rtrim($records[0]['content'] ?? '', '.') === $input['tunnelId'].'.cfargotunnel.com' && ($records[0]['proxied'] ?? false) === true,
            409, 'Het proxied DNS-record naar deze tunnel ontbreekt of wijkt af.');

        return array_intersect_key($input, array_flip(['hostname', 'service', 'tunnelId', 'accountId', 'zoneId']));
    }

    private function request(array $input, string $method, string $path, array $body = []): array
    {
        try {
            $response = Http::withToken($input['token'])->acceptJson()->timeout(15)->connectTimeout(5)->withoutRedirecting()
                ->send($method, 'https://api.cloudflare.com/client/v4'.$path, $method === 'GET' ? ['query' => $body] : ['json' => $body]);
            $result = $response->json('result');
            abort_unless($response->successful() && $response->json('success') === true && is_array($result), 502);

            return $result;
        } catch (\Throwable) {
            abort(502, 'Cloudflare-opdracht niet bevestigd. Controleer tokenrechten, IDs en de huidige tunnel/DNS-configuratie. Geen automatische herhaling of rollback.');
        }
    }

    public function prepare(array $input, array $settings): array
    {
        $zone = $this->request($input, 'GET', '/zones/'.$input['zoneId']);
        abort_unless(($zone['account']['id'] ?? '') === $input['accountId'] && ($zone['status'] ?? '') === 'active', 422, 'De zone hoort niet bij dit account of is niet actief.');
        $base = $settings['baseDomain'];
        $zoneName = $zone['name'] ?? '';
        abort_unless($base === $zoneName || str_ends_with($base, '.'.$zoneName), 422, 'De routingbasis hoort niet bij deze DNS-zone.');
        $path = '/accounts/'.$input['accountId'].'/cfd_tunnel/'.$input['tunnelId'].'/configurations';
        $snapshot = $this->request($input, 'GET', $path);
        abort_unless(($snapshot['source'] ?? '') === 'cloudflare', 422, 'Alleen een via het Cloudflare-dashboard beheerde tunnel wordt ondersteund.');
        $config = $snapshot['config'] ?? [];
        $ingress = $config['ingress'] ?? [];
        abort_unless(is_array($ingress) && count($ingress) >= 1 && count($ingress) <= 100
            && empty($ingress[array_key_last($ingress)]['hostname']) && empty($ingress[array_key_last($ingress)]['path']), 422, 'Ongeldige bestaande tunnelconfiguratie: een laatste catch-all is vereist.');
        abort_if(! empty($config['originRequest']['httpHostHeader']) || ! empty($config['originRequest']['noTLSVerify']), 422, 'De globale tunnelinstellingen overschrijven Host of schakelen TLS-controle uit. Corrigeer dat eerst voor deze routering.');
        $wildcard = '*.'.$base;
        $rule = ['hostname' => $wildcard, 'service' => $input['service']];
        $found = false;
        foreach ($ingress as $position => $existing) {
            abort_if(($existing['hostname'] ?? '') !== $wildcard && str_ends_with($existing['hostname'] ?? '', '.'.$base), 409, 'Er bestaan al afzonderlijke tunneldomeinen onder deze namespace. Kies een vrije domeinbasis.');
            if (($existing['hostname'] ?? '') === $wildcard) {
                abort_unless(($existing['service'] ?? '') === $input['service'] && empty($existing['path'])
                    && empty($existing['originRequest']['httpHostHeader']) && empty($existing['originRequest']['noTLSVerify']), 409, 'De wildcard bestaat al met een afwijkende tunnelroute. Deze wordt niet overschreven.');
                abort_unless($position === 0, 409, 'De bestaande wildcard moet vooraan staan om overschaduwing door andere regels te voorkomen.');
                $found = true;
            }
        }
        $dnsPath = '/zones/'.$input['zoneId'].'/dns_records';
        $records = $this->request($input, 'GET', $dnsPath, ['name' => $wildcard, 'per_page' => 100]);
        $target = $input['tunnelId'].'.cfargotunnel.com';
        abort_unless(count($records) <= 1, 409, 'Er bestaan al conflicterende wildcard-DNS-records.');
        if ($records) {
            abort_unless(($records[0]['type'] ?? '') === 'CNAME' && rtrim($records[0]['content'] ?? '', '.') === $target
                && ($records[0]['proxied'] ?? false) === true, 409, 'Bestaande wildcard-DNS wijkt af en wordt niet overschreven.');
        }
        if (! $found) {
            $fresh = $this->request($input, 'GET', $path);
            abort_unless(($fresh['version'] ?? null) === ($snapshot['version'] ?? null) && ($fresh['config'] ?? null) === $config, 409, 'Tunnel is tijdens voorbereiding gewijzigd. Begin opnieuw.');
            array_unshift($ingress, $rule);
            $config['ingress'] = $ingress;
            $this->request($input, 'PUT', $path, ['config' => $config]);
        }
        if (! $records) {
            $this->request($input, 'POST', $dnsPath, ['type' => 'CNAME', 'name' => $wildcard, 'content' => $target, 'proxied' => true, 'ttl' => 1,
                'comment' => 'Olympra routing namespace']);
        }
        $verified = $this->request($input, 'GET', $path);
        $dns = $this->request($input, 'GET', $dnsPath, ['name' => $wildcard, 'per_page' => 100]);
        abort_unless(($verified['config'] ?? null) === $config && count($dns) === 1 && ($dns[0]['type'] ?? '') === 'CNAME'
            && rtrim($dns[0]['content'] ?? '', '.') === $target && ($dns[0]['proxied'] ?? false) === true, 502, 'Cloudflare-configuratie nog niet volledig bevestigd. Controleer de bestaande instellingen voordat je opnieuw probeert.');

        return ['wildcard' => $wildcard, 'service' => $input['service'], 'tunnelId' => $input['tunnelId'], 'accountId' => $input['accountId'], 'zoneId' => $input['zoneId']];
    }
}
