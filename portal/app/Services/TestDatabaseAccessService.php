<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\TestDatabaseAccess;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TestDatabaseAccessService
{
    public function __construct(private TestDatabaseHost $host) {}

    public function change(User $user, int $quota): void
    {
        Cache::lock('test-database-setup', 120)->block(5, function () use ($user, $quota): void {
            $configuration = Setting::current();
            $setup = $configuration['databaseHostSetup'] ?? [];
            $access = TestDatabaseAccess::find($user->id);
            if ($quota === 0 && ! $access) {
                return;
            }

            if ($quota > 0) {
                abort_unless($user->fresh()?->is_active && ! empty($setup['checked']) && ! empty($setup['routeConfirmed']),
                    422, 'Rond de database-installatie af en kies een actief account.');
                $this->host->provision($configuration, $setup['hostId'] ?? '');
            }

            if ($quota > 0) {
                $access = DB::transaction(function () use ($user, $access, $setup, $quota): TestDatabaseAccess {
                    abort_unless(User::whereKey($user->id)->lockForUpdate()->first()?->is_active, 422, 'Dit account is niet actief.');
                    $record = $access ?? new TestDatabaseAccess([
                        'user_id' => $user->id, 'host_id' => $setup['hostId'],
                        'enabled' => false, 'credentials' => [
                            'pgadmin' => 'dse-'.bin2hex(random_bytes(10)).'@example.com',
                            'pgadminPassword' => Str::password(32, symbols: false), 'databases' => [],
                        ],
                    ]);
                    $record->quota = $quota;
                    $record->save();

                    return $record;
                });
            }
            if ($quota > 0 && $access->enabled) {
                return;
            }

            $access->update(['enabled' => false]);
            if ($quota > 0) {
                $this->host->verify($configuration, $access->host_id);
            }
            $this->setRemoteAccess($configuration, $access, $quota > 0);
            $access->update(['quota' => $quota, 'enabled' => $quota > 0]);
        });
    }

    public function create(User $user, string $label): void
    {
        Cache::lock('test-database-setup', 120)->block(5, function () use ($user, $label): void {
            $access = TestDatabaseAccess::find($user->id);
            abort_unless($user->fresh()?->is_active && $access?->enabled, 403);
            $configuration = Setting::current();
            $credentials = $access->credentials;
            $existing = collect($credentials['databases'])->firstWhere('label', $label);
            abort_if($existing && $existing['ready'], 422, 'Je hebt al een database met deze naam.');
            abort_if(! $existing && count($credentials['databases']) >= $access->quota, 422, 'Je databaselimiet is bereikt.');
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
    }
}
