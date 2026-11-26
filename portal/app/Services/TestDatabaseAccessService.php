<?php

namespace App\Services;

use App\Models\Application;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\TestDatabaseAccess;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TestDatabaseAccessService
{
    public function __construct(private TestDatabaseHost $host) {}

    public static function selfServiceQuota(array $setup, ?ManagedServer $host): int
    {
        return ! empty($setup['checked']) && TestDatabaseHost::pgAdminUrl($setup, $host) !== ''
            ? (int) ($setup['defaultQuota'] ?? 1) : 0;
    }

    public function change(User $user, int $quota): void
    {
        if ($quota === 0) {
            DB::transaction(function () use ($user): void {
                $current = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $current->forceFill(['test_database_quota' => 0])->save();
                $this->markRevoked($current->id);
            });

            return;
        }

        Cache::lock('test-database-setup', 120)->block(5, function () use ($user, $quota): void {
            $configuration = Setting::current();
            $setup = $configuration['databaseHostSetup'] ?? [];
            $host = ManagedServer::find($setup['hostId'] ?? '');
            abort_unless(self::selfServiceQuota($setup, $host) > 0, 422, 'Rond de database-installatie af.');
            $this->activate($configuration, $user, $setup['hostId'], $quota, explicitGrant: true);
        });
    }

    public static function accessQuota(User $user, ?TestDatabaseAccess $access, int $default): int
    {
        return $access?->quota === 0 ? 0 : ($user->test_database_quota ?? $default);
    }

    // The caller holds the user row lock in the same transaction as the account change.
    public function markRevoked(int $userId): void
    {
        TestDatabaseAccess::whereKey($userId)->where('quota', '>', 0)->update([
            'enabled' => false, 'quota' => 0, 'revocation_pending' => true,
        ]);
    }

    public function retryRevocations(): void
    {
        foreach (TestDatabaseAccess::where('revocation_pending', true)->lazyById(100, 'user_id') as $record) {
            try {
                Cache::lock('test-database-setup', 120)->block(5, function () use ($record): void {
                    $access = TestDatabaseAccess::whereKey($record->user_id)->where('revocation_pending', true)->first();
                    if ($access) {
                        $this->setRemoteAccess(Setting::current(), $access, false);
                        $credentials = $access->credentials;
                        foreach ($credentials['stackReaders'] ?? [] as $id => $reader) {
                            $credentials['stackReaders'][$id]['ready'] = false;
                        }
                        $access->update(['revocation_pending' => false, 'credentials' => $credentials]);
                    }
                });
            } catch (\Throwable $error) {
                report($error);
            }
        }
    }

    private function activate(array $configuration, User $user, string $hostId, int $quota, bool $explicitGrant = false): TestDatabaseAccess
    {
        $this->host->provision($configuration, $hostId);
        $record = DB::transaction(function () use ($user, $hostId, $quota, $explicitGrant): TestDatabaseAccess {
            $current = User::whereKey($user->id)->lockForUpdate()->first();
            abort_unless($current?->is_active, 403);
            $access = TestDatabaseAccess::find($user->id);
            abort_if($access && $access->host_id !== $hostId, 409, 'Je toegang hoort bij een andere databasehost.');
            $effectiveQuota = $explicitGrant ? $quota : self::accessQuota($current, $access, $quota);
            abort_unless($effectiveQuota > 0, 403, 'Je persoonlijke databasetoegang is ingetrokken.');
            $email = strtolower(trim((string) $current->email));
            abort_unless($access || filter_var($email, FILTER_VALIDATE_EMAIL), 422, 'Je Olympra-account heeft een geldig e-mailadres nodig.');
            $record = $access ?? new TestDatabaseAccess([
                'user_id' => $user->id, 'host_id' => $hostId, 'enabled' => false,
                'credentials' => ['pgadmin' => $email,
                    'pgadminPassword' => Str::password(32, symbols: false), 'databases' => []],
            ]);
            $record->quota = $effectiveQuota;
            $record->save();
            if ($explicitGrant) {
                $current->forceFill(['test_database_quota' => $effectiveQuota])->save();
            }

            return $record;
        });
        if (! $record->enabled) {
            $this->host->verify($configuration, $record->host_id);
            $this->setRemoteAccess($configuration, $record, true);
            abort_unless(TestDatabaseAccess::whereKey($record->user_id)->where('quota', '>', 0)
                ->update(['enabled' => true, 'revocation_pending' => false]), 403, 'Je persoonlijke databasetoegang is ingetrokken.');
        }

        return $record;
    }

    public function activatePgAdmin(User $user): void
    {
        Cache::lock('test-database-setup', 120)->block(5, function () use ($user): void {
            $user = $user->fresh();
            abort_unless($user?->is_active, 403);
            $configuration = Setting::current();
            $setup = $configuration['databaseHostSetup'] ?? [];
            $host = ManagedServer::find($setup['hostId'] ?? '');
            $quota = self::selfServiceQuota($setup, $host);
            abort_unless($quota > 0, 409, 'Rond de inrichting van pgAdmin af.');
            $this->activate($configuration, $user, $host->id, $quota);
        });
    }

    public function create(User $user, string $label): void
    {
        Cache::lock('test-database-setup', 120)->block(5, function () use ($user, $label): void {
            $access = TestDatabaseAccess::find($user->id);
            $user = $user->fresh();
            abort_unless($user?->is_active, 403);
            $configuration = Setting::current();
            $setup = $configuration['databaseHostSetup'] ?? [];
            $host = ManagedServer::find($setup['hostId'] ?? '');
            $quota = self::selfServiceQuota($setup, $host);
            abort_unless($quota > 0, 409, 'Databasezelfservice is nog niet ingericht.');
            $quota = self::accessQuota($user, $access, $quota);
            abort_unless($quota > 0, 403, 'Je persoonlijke databasetoegang is ingetrokken.');
            abort_if($access && $access->host_id !== $host->id, 409, 'Je toegang hoort bij een andere databasehost.');
            $access = $access?->enabled ? $access : $this->activate($configuration, $user, $host->id, $quota);
            $credentials = $access->credentials;
            $existing = collect($credentials['databases'])->firstWhere('label', $label);
            abort_if($existing && $existing['ready'], 422, 'Je hebt al een database met deze naam.');
            abort_if(! $existing && count($credentials['databases']) >= $quota, 422, 'Je databaselimiet is bereikt.');
            $record = $existing ?? [
                'label' => $label, 'name' => 'dse_db_'.bin2hex(random_bytes(10)),
                'password' => Str::password(32, symbols: false),
                'appPassword' => Str::password(32, symbols: false), 'ready' => false,
            ];
            $credentials['databases'][$record['name']] = $record;
            $access->update(['credentials' => $credentials]);
            $this->host->verify($configuration, $access->host_id);

            $name = $record['name'];
            $password = $record['password'];
            $appPassword = $record['appPassword'];
            // Alle SQL-identifiers en wachtwoorden in dit script worden door DSEHub gegenereerd.
            abort_unless(preg_match('/^dse_db_[0-9a-f]{20}$/D', $name)
                && preg_match('/^[a-zA-Z0-9]{32}$/D', $password)
                && preg_match('/^[a-zA-Z0-9]{32}$/D', $appPassword), 500);
            $dbLogin = $name.'_login';
            $appLogin = $name.'_app';
            $script = <<<BASH
sql postgres <<'SQL'
SELECT 'CREATE ROLE $name NOLOGIN' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '$name') \gexec
SELECT 'CREATE DATABASE $name OWNER $name' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '$name') \gexec
REVOKE ALL ON DATABASE $name FROM PUBLIC;
SELECT 'CREATE ROLE $dbLogin NOLOGIN' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '$dbLogin') \gexec
GRANT olympra_database_users, $name TO $dbLogin;
GRANT CONNECT ON DATABASE $name TO $dbLogin;
ALTER ROLE $dbLogin LOGIN PASSWORD '$password';
SELECT 'CREATE ROLE $appLogin NOLOGIN' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '$appLogin') \gexec
GRANT olympra_database_users TO $appLogin;
GRANT $name TO $appLogin WITH INHERIT FALSE, SET FALSE;
GRANT CONNECT ON DATABASE $name TO $appLogin;
ALTER ROLE $appLogin LOGIN PASSWORD '$appPassword';
SQL
sql $name <<'SQL'
GRANT USAGE ON SCHEMA public TO $appLogin;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO $appLogin;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO $appLogin;
ALTER DEFAULT PRIVILEGES FOR ROLE $dbLogin IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO $appLogin;
ALTER DEFAULT PRIVILEGES FOR ROLE $dbLogin IN SCHEMA public
  GRANT USAGE, SELECT ON SEQUENCES TO $appLogin;
SQL
BASH;
            $this->host->execute($configuration, $access->host_id, $script);
            $credentials['databases'][$name]['ready'] = true;
            $access->update(['credentials' => $credentials]);
        });
    }

    public function grantStackReader(User $user, string $stackId): void
    {
        Cache::lock('test-database-setup', 120)->block(5, function () use ($user, $stackId): void {
            $user = $user->fresh();
            abort_unless($user?->is_active && $user->isSuperUser(), 403);
            $stack = Application::where('engine', 'coolify')->where('user_id', $user->id)->findOrFail($stackId);
            $access = TestDatabaseAccess::find($user->id);
            abort_unless($access?->enabled, 409, 'Maak eerst je persoonlijke pgAdmin-account aan.');
            $configuration = Setting::current();
            $hostId = $configuration['databaseHostSetup']['hostId'] ?? '';
            $host = ManagedServer::find($hostId);
            $central = app(CentralDatabase::class);
            $settings = $central->active();
            $database = $stack->provider_data['centralDatabase'] ?? [];
            $name = $database['database'] ?? '';
            $owner = $database['username'] ?? '';
            abort_unless($host && $host->id === $access->host_id && $host->host === $settings['host']
                && filter_var($host->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                && $settings['engine'] === 'pgsql' && (int) $settings['port'] === 5432
                && ($database['state'] ?? '') === 'ready' && ($database['fingerprint'] ?? '') === $central->fingerprint($settings)
                && CentralDatabase::validPostgresName($name) && preg_match('/^op_[a-f0-9]{20}$/D', $owner),
                409, 'Deze centrale PostgreSQL-database wordt niet beheerd op de pgAdmin-host.');
            $credentials = $access->credentials;
            $existing = $credentials['stackReaders'][$stackId] ?? null;
            abort_if($existing && $existing['database'] !== $name, 409, 'De database van deze stack is gewijzigd.');
            $reader = $existing ?? ['username' => 'oly_read_'.bin2hex(random_bytes(12)), 'password' => bin2hex(random_bytes(24))];
            abort_unless(preg_match('/^oly_read_[a-f0-9]{24}$/D', $reader['username'])
                && preg_match('/^[a-f0-9]{48}$/D', $reader['password'])
                && filter_var($credentials['pgadmin'], FILTER_VALIDATE_EMAIL), 500);
            $credentials['stackReaders'][$stackId] = [...$reader, 'database' => $name, 'ready' => false];
            $access->update(['credentials' => $credentials]);
            $script = strtr(file_get_contents(resource_path('provisioning/central-postgres-reader.sh')), [
                'DATABASENAME' => $name, 'OWNERNAME' => $owner, 'DATABASEHOST' => $host->host, 'DATABASEPORT' => '5432',
                'READERNAME' => $reader['username'], 'READERPASS' => $reader['password'],
                'PGADMINACCOUNT' => base64_encode($credentials['pgadmin']),
                'STACKDISPLAYNAME' => json_encode($stack->slug.' · '.(ManagedServer::find($stack->server_id)?->coolify['environment'] ?? '').' (alleen-lezen)', JSON_THROW_ON_ERROR),
            ]);
            $this->host->execute($configuration, $host->id, $script, 75);
            $credentials['stackReaders'][$stackId]['ready'] = true;
            abort_unless(TestDatabaseAccess::whereKey($user->id)->where('enabled', true)
                ->update(['credentials' => $credentials]), 409, 'Je pgAdmin-toegang is ingetrokken.');
        });
    }

    public function resetPgAdmin(User $user): void
    {
        Cache::lock('test-database-setup', 120)->block(5, function () use ($user): void {
            $access = TestDatabaseAccess::find($user->id);
            abort_unless($user->fresh()?->is_active && $access?->enabled, 403);
            $credentials = $access->credentials;
            $credentials['pendingPgadminPassword'] ??= Str::password(32, symbols: false);
            $access->update(['credentials' => $credentials]);
            $this->setRemoteAccess(Setting::current(), $access, true, rotate: true);
            $credentials['pgadminPassword'] = $credentials['pendingPgadminPassword'];
            unset($credentials['pendingPgadminPassword']);
            $access->update(['credentials' => $credentials]);
        });
    }

    private function setRemoteAccess(array $configuration, TestDatabaseAccess $access, bool $enable, bool $rotate = false): void
    {
        $credentials = $access->credentials;
        $payload = base64_encode(json_encode([
            'email' => $credentials['pgadmin'], 'password' => $rotate ? $credentials['pendingPgadminPassword'] : $credentials['pgadminPassword'],
            'enable' => $enable, 'rotate' => $rotate,
        ], JSON_THROW_ON_ERROR));
        $sql = '';
        foreach ($rotate ? [] : $credentials['databases'] as $database) {
            $name = $database['name'];
            abort_unless(preg_match('/^dse_db_[0-9a-f]{20}$/D', $name), 500);
            $login = $name.'_login';
            $state = $enable && $database['ready'] ? 'LOGIN' : 'NOLOGIN';
            $sql .= "SELECT 'ALTER ROLE $login $state' WHERE EXISTS (SELECT FROM pg_roles WHERE rolname = '$login') \\gexec\n";
            if (! $enable) {
                $sql .= "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename = '$login';\n";
            }
        }
        $pgadmin = <<<'BASH'
printf '%s' "$payload" | docker_guest exec -i olympra-pgadmin /venv/bin/python3 -c "$(cat <<'PY'
import base64, json, os, runpy, subprocess, sys, tempfile

data = json.loads(base64.b64decode(sys.stdin.buffer.read(), validate=True))
setup = [sys.executable, "/pgadmin4/setup.py"]
if data["enable"] and not data["rotate"]:
    fd, path = tempfile.mkstemp()
    try:
        with os.fdopen(fd, "w") as users:
            json.dump({"users": [{"username": data["email"], "email": data["email"],
                "password": data["password"], "role": "User", "active": True, "auth_source": "internal"}]}, users)
        subprocess.run(setup + ["load-users", path], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    finally:
        os.unlink(path)
    sys.path.insert(0, "/pgadmin4")
    import config
    from flask_security.utils import verify_password
    from pgadmin import create_app
    from pgadmin.model import User
    with create_app().app_context():
        user = User.query.filter_by(email=data["email"], auth_source="internal").one()
        if user.username != data["email"] or not verify_password(data["password"], user.password):
            raise RuntimeError("pgAdmin account does not match the stored credentials")
options = ["update-user", data["email"], "--active" if data["enable"] else "--inactive"]
if data["rotate"]:
    sys.path.insert(0, "/pgadmin4")
    sys.argv = [setup[1], *options, "--password", data["password"]]
    with open(os.devnull, "w") as sink:
        sys.stdout = sys.stderr = sink
        runpy.run_path(setup[1], run_name="__main__")
else:
    subprocess.run(setup + options, check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
PY
)"
BASH;
        $script = "payload='$payload'\n";
        if ($sql !== '') {
            $script .= "sql postgres <<'SQL'\n".$sql."SQL\n";
        }
        $this->host->execute($configuration, $access->host_id, $script.$pgadmin);
        if (! $enable && ! $rotate && ! empty($credentials['stackReaders'])) {
            $sql = '';
            foreach ($credentials['stackReaders'] as $reader) {
                $login = $reader['username'];
                abort_unless(preg_match('/^oly_read_[a-f0-9]{24}$/D', $login), 500);
                $sql .= "SELECT 'ALTER ROLE $login NOLOGIN' WHERE EXISTS (SELECT FROM pg_roles WHERE rolname = '$login') \\gexec\n";
                $sql .= "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename = '$login';\n";
            }
            $this->host->execute($configuration, $access->host_id,
                "docker_guest exec -i olympra-central-postgres psql -Xq -U postgres -d postgres -v ON_ERROR_STOP=1 <<'SQL'\n".$sql."SQL");
        }
    }
}
