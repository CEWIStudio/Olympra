<?php

namespace App\Services;

use App\Models\Application;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class StackCatalog
{
    public function profiles(): array
    {
        return collect(config('stack-catalog'))->map(fn ($profile, $id) => ['id' => $id, ...$profile])->values()->all();
    }

    public function profile(?string $id): ?array
    {
        if (! $id) {
            return null;
        }
        $profile = config('stack-catalog.'.$id);
        abort_unless(is_array($profile), 422, 'Onbekend catalogusprofiel.');

        return $profile;
    }

    public function allocations(?string $id, string $mode, array $budget): array
    {
        $profile = $this->profile($id);
        $parts = [];
        if ($profile && $mode === 'stack') {
            $parts['database'] = ['memory_mib' => 512, 'cpus' => 0.5, 'pids' => 128];
        }
        if ($profile && $profile['redis']) {
            $parts['redis'] = ['memory_mib' => 128, 'cpus' => 0.25, 'pids' => 64];
        }
        $parts['app'] = ['memory_mib' => $budget['memoryMiB'] - array_sum(array_column($parts, 'memory_mib')),
            'cpus' => round($budget['cpus'] - array_sum(array_column($parts, 'cpus')), 3),
            'pids' => $budget['pids'] - array_sum(array_column($parts, 'pids'))];
        abort_unless($parts['app']['memory_mib'] >= 128 && $parts['app']['cpus'] >= 0.1 && $parts['app']['pids'] >= 32, 422, 'Het stackbudget is te klein voor applicatie en gekozen database/cache.');

        return $parts;
    }

    private function limits(string $service): array
    {
        $prefix = '${OLYMPRA_'.strtoupper($service).'_';

        return ['mem_limit' => $prefix.'MEMORY_MIB}m', 'memswap_limit' => $prefix.'MEMORY_MIB}m',
            'cpus' => $prefix.'CPUS}', 'pids_limit' => $prefix.'PIDS}'];
    }

    public function compose(string $id, string $mode): array
    {
        $profile = $this->profile($id);
        abort_unless(in_array($mode, ['none', 'stack', 'central'], true) && ($mode === 'none' || $profile['database']), 422, 'Dit profiel ondersteunt deze databasekeuze niet.');
        $app = ['build' => '.', 'ports' => ['${OLYMPRA_PORT}:${OLYMPRA_CONTAINER_PORT}'],
            'restart' => 'unless-stopped', ...$this->limits('app')];
        $services = [];
        $environment = [];
        $volumes = [];
        if ($mode !== 'none') {
            foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DATABASE_URL', 'DB_SSLMODE', 'PGSSLMODE', 'PGSSLROOTCERT', 'MYSQL_ATTR_SSL_CA'] as $key) {
                $environment[$key] = '${'.$key.'}';
            }
        }
        if ($mode === 'stack') {
            if ($profile['database'] === 'mysql') {
                $database = ['image' => 'mariadb:11.8@sha256:e1d5495f445654134f226f55a41ce0da227116f6f27f283101f405c794d841fc', 'environment' => ['MARIADB_DATABASE' => '${DB_DATABASE}', 'MARIADB_USER' => '${DB_USERNAME}', 'MARIADB_PASSWORD' => '${DB_PASSWORD}', 'MARIADB_ROOT_PASSWORD' => '${DATABASE_ROOT_PASSWORD}'],
                    'volumes' => ['database-data:/var/lib/mysql'], 'healthcheck' => ['test' => ['CMD', 'healthcheck.sh', '--connect', '--innodb_initialized'], 'interval' => '10s', 'timeout' => '5s', 'retries' => 10]];
            } else {
                $database = ['image' => 'postgres:17-alpine@sha256:f9cf3e1f0066f0eb0c48707d864f0ac5941e9ff454a072077d97a4d278d07d73', 'environment' => ['POSTGRES_DB' => '${DB_DATABASE}', 'POSTGRES_USER' => '${DB_USERNAME}', 'POSTGRES_PASSWORD' => '${DB_PASSWORD}'],
                    'volumes' => ['database-data:/var/lib/postgresql/data'], 'healthcheck' => ['test' => ['CMD-SHELL', 'pg_isready -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"'], 'interval' => '10s', 'timeout' => '5s', 'retries' => 10]];
            }
            $services['database'] = [...$database, 'restart' => 'unless-stopped', ...$this->limits('database')];
            $app['depends_on']['database'] = ['condition' => 'service_healthy'];
            $volumes['database-data'] = (object) [];
        }
        if ($profile['redis']) {
            $services['redis'] = ['image' => 'redis:7.4-alpine@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe', 'command' => ['redis-server', '--requirepass', '${REDIS_PASSWORD}'], 'restart' => 'unless-stopped', ...$this->limits('redis')];
            foreach (['REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD', 'REDIS_URL'] as $key) {
                $environment[$key] = '${'.$key.'}';
            }
        }
        if ($environment) {
            $app['environment'] = $environment;
        }

        return ['services' => ['app' => $app, ...$services], ...($volumes ? ['volumes' => $volumes] : [])];
    }

    public function credentials(string $id, string $mode, string $slug, string $environmentName = 'test'): array
    {
        $profile = $this->profile($id);
        $environment = [];
        $central = null;
        if ($mode !== 'none') {
            $password = bin2hex(random_bytes(32));
            $database = 'op_'.bin2hex(random_bytes(10));
            $username = 'op_'.bin2hex(random_bytes(10));
            $host = 'database';
            $port = $profile['database'] === 'mysql' ? 3306 : 5432;
            if ($mode === 'central') {
                $settings = app(CentralDatabase::class)->active();
                abort_unless($settings['engine'] === $profile['database'], 422, 'De centrale database-engine past niet bij dit catalogusprofiel.');
                if ($settings['engine'] === 'pgsql') {
                    $database = app(CentralDatabase::class)->postgresName($settings, $slug, $environmentName);
                }
                $host = $settings['host'];
                $port = $settings['port'];
                $central = ['state' => 'pending', 'fingerprint' => app(CentralDatabase::class)->fingerprint($settings), 'database' => $database, 'username' => $username];
            }
            $scheme = $profile['database'] === 'mysql' ? 'mysql' : 'postgresql';
            $environment = ['DB_CONNECTION' => $profile['database'], 'DB_HOST' => $host, 'DB_PORT' => (string) $port,
                'DB_DATABASE' => $database, 'DB_USERNAME' => $username, 'DB_PASSWORD' => $password,
                'DATABASE_URL' => $scheme.'://'.$username.':'.$password.'@'.$host.':'.$port.'/'.$database.($mode === 'central' && $scheme === 'postgresql' ? '?sslmode=verify-full&sslrootcert=%2Fetc%2Fssl%2Fcerts%2Fca-certificates.crt' : ''),
                'DB_SSLMODE' => $mode === 'central' ? 'verify-full' : 'disable', 'PGSSLMODE' => $mode === 'central' ? 'verify-full' : 'disable',
                'PGSSLROOTCERT' => $mode === 'central' ? '/etc/ssl/certs/ca-certificates.crt' : '',
                'MYSQL_ATTR_SSL_CA' => $mode === 'central' ? '/etc/ssl/certs/ca-certificates.crt' : ''];
            if ($mode === 'stack' && $profile['database'] === 'mysql') {
                $environment['DATABASE_ROOT_PASSWORD'] = bin2hex(random_bytes(32));
            }
        }
        if ($profile['redis']) {
            $password = bin2hex(random_bytes(32));
            $environment += ['REDIS_HOST' => 'redis', 'REDIS_PORT' => '6379', 'REDIS_PASSWORD' => $password, 'REDIS_URL' => 'redis://:'.$password.'@redis:6379'];
        }

        return ['environment' => $environment, 'managedEnvironmentKeys' => array_keys($environment), 'centralDatabase' => $central];
    }

    public function connections(Application $app): array
    {
        if ($connection = $this->connection($app)) {
            return [$connection];
        }
        if (! $app->isDirectStack()) {
            return [];
        }

        $config = $app->provider_data;
        $connections = [];
        if (($config['databaseMode'] ?? null) === 'central' && isset($config['centralDatabase']['database'])) {
            $database = $config['centralDatabase'];
            $address = parse_url($config['composeSecrets']['OLYMPRA_CENTRAL_DATABASE_URL'] ?? '');
            $connections[] = [
                'mode' => 'central', 'engine' => 'pgsql', 'host' => $address['host'] ?? null,
                'port' => $address['port'] ?? 5432, 'database' => $database['database'],
                'username' => $database['username'] ?? null, 'state' => $database['state'] ?? null,
            ];
        }

        try {
            $compose = Yaml::parse($config['compose'] ?? '');
        } catch (ParseException) {
            return $connections;
        }

        foreach ($compose['services'] ?? [] as $service => $spec) {
            if (! preg_match('~^(?:docker\.io/)?(?:library/)?postgres(?=[:@]|$)~D', $spec['image'] ?? '')) {
                continue;
            }
            $environment = $spec['environment'] ?? [];
            if (array_is_list($environment)) {
                $values = [];
                foreach ($environment as $entry) {
                    [$key, $value] = array_pad(explode('=', $entry, 2), 2, null);
                    $values[$key] = $value;
                }
                $environment = $values;
            }
            $username = $environment['POSTGRES_USER'] ?? null;
            $database = $environment['POSTGRES_DB'] ?? null;
            $connections[] = [
                'mode' => 'stack', 'engine' => 'pgsql', 'host' => $service, 'port' => 5432,
                'database' => is_string($database) && preg_match('/^[\w.-]+$/D', $database) ? $database : null,
                'username' => is_string($username) && preg_match('/^[\w.-]+$/D', $username) ? $username : null,
            ];
        }

        return $connections;
    }

    public function connection(Application $app): ?array
    {
        $values = $app->provider_data['environment'] ?? [];
        if (empty($app->provider_data['catalog']) || ($app->provider_data['databaseMode'] ?? 'none') === 'none') {
            return null;
        }

        return ['mode' => $app->provider_data['databaseMode'], 'engine' => $values['DB_CONNECTION'], 'host' => $values['DB_HOST'],
            'port' => $values['DB_PORT'], 'database' => $values['DB_DATABASE'], 'username' => $values['DB_USERNAME'], 'passwordManaged' => true,
            'state' => $app->provider_data['centralDatabase']['state'] ?? 'stack', 'publicPort' => false];
    }
}
