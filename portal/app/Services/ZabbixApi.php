<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class ZabbixApi
{
    private ?string $version = null;

    public function __construct(private array $config) {}

    public static function validateUrl(string $url): void
    {
        $parts = parse_url($url);
        abort_unless($parts && ($parts['scheme'] ?? '') === 'https' && ! empty($parts['host']) && ! isset($parts['user'],$parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment']) && str_ends_with($parts['path'] ?? '', '/api_jsonrpc.php'), 422, 'Gebruik de HTTPS-URL van api_jsonrpc.php, zonder gebruikersgegevens of queryparameters.');
        abort_if(isset($parts['user']) || isset($parts['pass']), 422, 'Gebruikersgegevens in de API-URL zijn niet toegestaan.');
    }

    public function version(): string
    {
        if ($this->version !== null) {
            return $this->version;
        }
        $value = $this->call('apiinfo.version', []);
        abort_unless(is_string($value) && preg_match('/^[678]\.\d+\.\d+(?:[a-z0-9.-]*)?$/iD', $value), 422, 'Deze Zabbix API-versie wordt niet ondersteund; gebruik Zabbix 6.0 of nieuwer tot en met 8.x.');

        return $this->version = $value;
    }

    public function call(string $method, array $params): mixed
    {
        abort_unless(in_array($method, ['apiinfo.version', 'hostgroup.get', 'template.get', 'proxy.get', 'host.get', 'host.create', 'host.delete'], true), 403);
        self::validateUrl($this->config['url'] ?? '');
        $payload = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params ?: (object) [], 'id' => 1];
        $client = Http::acceptJson()->connectTimeout(5)->timeout(15)->withoutRedirecting();
        $verify = true;
        if (! empty($this->config['caFile'])) {
            abort_unless(preg_match('/^[a-f0-9]{64}\.pem$/D', $this->config['caFile']), 422, 'Ongeldige Zabbix-CA.');
            $verify = config('olympra.zabbix_ca_directory').'/'.$this->config['caFile'];
            abort_unless(is_file($verify) && ! is_link($verify), 422, 'De Zabbix-CA ontbreekt. Upload die opnieuw.');
        }
        $client = $client->withOptions(['verify' => $verify, 'progress' => static function ($total, $downloaded): void {
            if ($downloaded > 2 * 1024 * 1024) {
                throw new \RuntimeException('Zabbix-respons te groot.');
            }
        }]);
        if ($method !== 'apiinfo.version') {
            abort_unless(! empty($this->config['token']), 422, 'Stel eerst een Zabbix API-token in.');
            if (version_compare($this->version(), '6.4.0', '<')) {
                $payload['auth'] = $this->config['token'];
            } else {
                $client = $client->withToken($this->config['token']);
            }
        }
        try {
            $response = $client->post($this->config['url'], $payload);
        } catch (\Throwable) {
            abort(502, 'Zabbix API niet bereikbaar. Controleer HTTPS, certificaatvertrouwen en netwerk.');
        }
        abort_unless($response->successful() && strlen($response->body()) <= 2 * 1024 * 1024, 502, 'Zabbix API gaf geen geldige succesvolle respons.');
        $data = $response->json();
        abort_unless(is_array($data) && ($data['jsonrpc'] ?? '') === '2.0' && ($data['id'] ?? null) === 1 && ! isset($data['error']) && array_key_exists('result', $data), 502, 'Zabbix weigert '.$method.'. Controleer API-token, rolrechten en gekozen instellingen.');

        return $data['result'];
    }

    public function catalog(): array
    {
        $version = $this->version();
        $groups = $this->call('hostgroup.get', ['output' => ['groupid', 'name'], 'limit' => 1000]);
        $templates = $this->call('template.get', ['output' => ['templateid', 'name'], 'limit' => 1000]);
        try {
            $proxies = $this->call('proxy.get', ['output' => ['proxyid', version_compare($version, '7.0.0', '>=') ? 'name' : 'host'], 'limit' => 1000]);
        } catch (\Throwable) {
            $proxies = [];
        }
        $shape = static function ($rows, string $key): array {
            return collect(is_array($rows) ? $rows : [])->take(1000)->filter(fn ($row) => is_array($row) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) ($row[$key] ?? '')))->map(fn ($row) => ['id' => (string) $row[$key], 'name' => mb_substr((string) ($row['name'] ?? $row['host'] ?? ''), 0, 200)])->sortBy('name')->values()->all();
        };

        return ['version' => $version, 'groups' => $shape($groups, 'groupid'), 'templates' => $shape($templates, 'templateid'), 'proxies' => $shape($proxies, 'proxyid')];
    }
}
