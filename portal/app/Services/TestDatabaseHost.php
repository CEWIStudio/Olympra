<?php

namespace App\Services;

use App\Models\ManagedServer;
use App\Models\VmProvision;
use Illuminate\Support\Str;

class TestDatabaseHost
{
    public static function lanUrl(string $ip): string
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && preg_match('/\A(?:10\.|172\.(?:1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $ip)
            ? 'http://'.$ip.':5050' : '';
    }

    public static function pgAdminUrl(array $setup, ?ManagedServer $server): string
    {
        if (! $server || $server->retiring_at || ($setup['hostId'] ?? null) !== $server->id || empty($setup['routeConfirmed'])) {
            return '';
        }

        return ($setup['url'] ?? '') ?: self::lanUrl($server->host);
    }

    public function provision(array $configuration, string $hostId): VmProvision
    {
        abort_unless(Str::isUuid($hostId) && ManagedServer::whereKey($hostId)->where('database_host', true)->whereNull('retiring_at')->exists(),
            422, 'Kies eerst een uitgerolde Databasehost voor Test.');
        $row = VmProvision::where('server_id', $hostId)->where('state', 'succeeded')
            ->where('cluster_key', hash('sha256', $configuration['proxmox']['url'] ?? ''))->latest()->first();
        abort_unless($row?->isTestDatabaseHost(), 422, 'Kies een databasehost die is uitgerold in de Test-omgeving.');

        return $row;
    }

    public function execute(array $configuration, string $hostId, string $script, int $timeout = 30): void
    {
        $provision = $this->provision($configuration, $hostId);
        $api = new Proxmox($configuration['proxmox'] ?? []);
        [$base, $vm] = app(ProvisionRecovery::class)->inspect($api, $provision);
        $uuid = $provision->plan['infrastructure']['uuid'] ?? '';
        abort_unless($uuid !== '' && preg_match('/(?:^|,)uuid=([^,]+)/i', $vm['smbios1'], $identity)
            && strcasecmp($identity[1], $uuid) === 0, 409, 'De VM-identiteit komt niet overeen met de opgeslagen uitrol.');
        $preamble = <<<'BASH'
set -Eeuo pipefail
uid=$(id -u olympra-apps)
docker_guest() { runuser -u olympra-apps -- env DOCKER_HOST="unix:///run/user/$uid/docker.sock" docker "$@"; }
sql() { docker_guest exec -i olympra-postgres psql -X -q -U postgres -d "$1" -v ON_ERROR_STOP=1 >/dev/null; }
BASH;
        $process = $api->request('POST', $base.'/agent/exec', [
            'command' => ['/usr/bin/timeout', (string) $timeout, '/bin/bash', '-s'], 'input-data' => $preamble."\n".$script."\n",
        ]);
        $api->waitExec($base, (int) $process['pid'], $timeout + 5);
    }

    public function enableBranding(array $configuration, string $hostId): void
    {
        $origin = Branding::pgAdminOrigin();
        abort_if($origin === '', 422, 'Stel eerst de HTTPS-URL van Olympra in.');
        $this->provision($configuration, $hostId);
        $server = ManagedServer::findOrFail($hostId);
        $script = file_get_contents(resource_path('provisioning/database-host.sh'));
        $this->execute($configuration, $hostId,
            'set -- test '.escapeshellarg($server->host).' '.escapeshellarg($origin)."\n".$script, 180);
    }

    public function verify(array $configuration, string $hostId): void
    {
        $setup = $configuration['databaseHostSetup'] ?? [];
        $lanAddress = '';
        if (($setup['hostId'] ?? null) === $hostId && empty($setup['url'])) {
            $server = ManagedServer::findOrFail($hostId);
            abort_if(self::lanUrl($server->host) === '', 422, 'Gebruik een interne HTTPS-URL voor deze databasehost.');
            $lanAddress = $server->host.':5050';
        }
        $this->execute($configuration, $hostId, 'expected_address='.escapeshellarg($lanAddress)."\n".<<<'BASH'
bindings=$(docker_guest port olympra-pgadmin 80/tcp)
if [[ -n $expected_address ]]; then
  pgadmin_address=$(grep -Fx -- "$expected_address" <<< "$bindings")
else
  pgadmin_address=${bindings%%$'\n'*}
fi
[[ $pgadmin_address =~ ^[0-9.]+:5050$ ]]
curl --fail --silent --max-time 4 "http://$pgadmin_address/misc/ping" >/dev/null
sql postgres <<'SQL'
DO $policy$
BEGIN
  IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'olympra_database_users' AND NOT rolcanlogin)
    OR NOT EXISTS (SELECT FROM pg_hba_file_rules WHERE rule_number = 1 AND type = 'host' AND address = 'all' AND database = ARRAY['samerole'] AND user_name = ARRAY['+olympra_database_users'] AND auth_method = 'scram-sha-256' AND error IS NULL)
    OR NOT EXISTS (SELECT FROM pg_hba_file_rules WHERE rule_number = 2 AND type = 'host' AND address = 'all' AND database = ARRAY['all'] AND user_name = ARRAY['+olympra_database_users'] AND auth_method = 'reject' AND error IS NULL)
  THEN RAISE EXCEPTION 'DSEHub database access policy is missing';
  END IF;
END
$policy$;
SQL
BASH);
    }
}
