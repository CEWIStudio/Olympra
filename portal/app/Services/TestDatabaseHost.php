<?php

namespace App\Services;

use App\Models\ManagedServer;
use App\Models\VmProvision;
use Illuminate\Support\Str;

class TestDatabaseHost
{
    public function provision(array $configuration, string $hostId): VmProvision
    {
        abort_unless(Str::isUuid($hostId) && ManagedServer::whereKey($hostId)->where('database_host', true)->whereNull('retiring_at')->exists(),
            422, 'Kies eerst een uitgerolde Databasehost voor Test.');
        $row = VmProvision::where('server_id', $hostId)->where('state', 'succeeded')
            ->where('cluster_key', hash('sha256', $configuration['proxmox']['url'] ?? ''))->latest()->first();
        abort_unless($row?->isTestDatabaseHost(), 422, 'Kies een databasehost die is uitgerold in de Test-omgeving.');

        return $row;
    }

    public function execute(array $configuration, string $hostId, string $script): void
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
            'command' => ['/usr/bin/timeout', '30', '/bin/bash', '-s'], 'input-data' => $preamble."\n".$script."\n",
        ]);
        $api->waitExec($base, (int) $process['pid'], 35);
    }

    public function verify(array $configuration, string $hostId): void
    {
        $this->execute($configuration, $hostId, <<<'BASH'
curl --fail --silent --max-time 4 http://127.0.0.1:5050/misc/ping >/dev/null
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
