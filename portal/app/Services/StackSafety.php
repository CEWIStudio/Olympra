<?php

namespace App\Services;

use App\Models\Application;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class StackSafety
{
    public function summarize(string $content, string $buildPack): array
    {
        abort_if(strlen($content) > 131072 || str_contains($content, "\0"), 422, 'Het buildbestand ontbreekt of is te groot.');
        if ($buildPack === 'dockerfile') {
            preg_match_all('/^\h*FROM\h+(?:--platform=\S+\h+)?([A-Za-z0-9_.\/:@-]+)(?=\s|$)/mi', $content, $images);

            return ['buildPack' => $buildPack, 'baseImages' => array_slice(array_values(array_unique($images[1])), 0, 30)];
        }
        try {
            $compose = Yaml::parse($content, Yaml::PARSE_EXCEPTION_ON_ALIAS);
        } catch (ParseException) {
            abort(422, 'Het Compose-bestand bevat ongeldige YAML.');
        }
        abort_unless(is_array($compose['services'] ?? null) && $compose['services'], 422, 'Dit Compose-bestand bevat geen services.');
        abort_if(count($compose['services']) > 50, 422, 'Dit Compose-bestand bevat te veel services voor de voorvertoning.');
        $services = [];
        $ports = [];
        foreach ($compose['services'] as $name => $service) {
            abort_unless(preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$/D', (string) $name) && is_array($service), 422, 'Een Compose-service is ongeldig.');
            $image = $service['image'] ?? null;
            $databaseEngine = null;
            if (is_string($image) && preg_match('~^(?:(?:docker\.io/)?library/)?(postgres|mysql|mariadb)(?:[:@]|$)~i', $image, $match)) {
                $databaseEngine = strtolower($match[1]) === 'postgres' ? 'pgsql' : 'mysql';
            }
            if (empty($service['profiles'])) {
                foreach (is_array($service['ports'] ?? null) ? $service['ports'] : [] as $mapping) {
                    $target = is_array($mapping) && ($mapping['protocol'] ?? 'tcp') === 'tcp' ? ($mapping['target'] ?? null) : null;
                    if ((is_string($mapping) || is_int($mapping)) && preg_match('~^(?:[^\s]+:)?([0-9]{1,5})(?:/tcp)?$~D', (string) $mapping, $match)) {
                        $target = $match[1];
                    }
                    if ((is_int($target) || (is_string($target) && ctype_digit($target))) && (int) $target >= 1 && (int) $target <= 65535) {
                        $ports[(int) $target] = true;
                    }
                }
            }
            $services[] = ['name' => $name,
                'image' => is_string($image) && preg_match('~^[A-Za-z0-9_.:/@-]{1,255}$~D', $image) ? $image : null,
                'build' => isset($service['build']), 'portMappings' => is_array($service['ports'] ?? null) ? count($service['ports']) : 0,
                'mounts' => is_array($service['volumes'] ?? null) ? count($service['volumes']) : 0,
                'envFile' => isset($service['env_file']), 'optional' => ! empty($service['profiles']), 'databaseEngine' => $databaseEngine];
        }

        $databases = [];
        foreach ($services as $database) {
            if ($database['databaseEngine'] === null) {
                continue;
            }
            $consumers = [];
            foreach ($compose['services'] as $name => $service) {
                if ($name === $database['name']) {
                    continue;
                }
                $keys = [];
                foreach (is_array($service['environment'] ?? null) ? $service['environment'] : [] as $key => $value) {
                    if (is_int($key) && is_string($value)) {
                        [$key, $value] = array_pad(explode('=', $value, 2), 2, null);
                    }
                    if (is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,99}$/D', $key)
                        && is_string($value) && ((preg_match('/^(?:DB_HOST|DATABASE_HOST|PGHOST|POSTGRES_HOST|MYSQL_HOST|MARIADB_HOST)$/iD', $key)
                            && $value === (string) $database['name'])
                            || preg_match('~^(?:postgres(?:ql)?|mysql|mariadb)://[^\r\n]*@'.preg_quote((string) $database['name'], '~').'(?=[:/?#]|$)~i', $value))) {
                        $keys[] = $key;
                    }
                }
                if ($keys) {
                    $consumers[] = ['service' => $name, 'variables' => $keys];
                }
            }
            $centralPlan = null;
            if ($database['databaseEngine'] === 'pgsql') {
                try {
                    $plan = app(CentralPostgresCompose::class)->prepare($compose, (string) $database['name']);
                    $centralPlan = ['possible' => true, 'consumers' => $plan['consumers']];
                } catch (\InvalidArgumentException $error) {
                    $centralPlan = ['possible' => false, 'reason' => $error->getMessage()];
                }
            }
            $databases[] = ['service' => $database['name'], 'engine' => $database['databaseEngine'], 'consumers' => $consumers,
                'centralPlan' => $centralPlan];
        }

        return ['buildPack' => $buildPack, 'services' => $services, 'databases' => $databases,
            'composeName' => is_string($compose['name'] ?? null) ? $compose['name'] : null,
            'containerPorts' => array_keys($ports),
            'includesOtherFiles' => isset($compose['include']) || array_any($compose['services'], fn ($service) => isset($service['extends']))];
    }

    public function verify(Application $app, string $sha): array
    {
        $config = $app->provider_data;
        $gitlab = GitLab::forApplication($app);
        $path = ltrim($config['path'], '/');
        $content = $gitlab->file($app->project, $path, $sha);
        abort_unless(is_string($content) && strlen($content) <= 131072 && ! str_contains($content, "\0"), 422, 'Het buildbestand ontbreekt of is te groot.');
        if ($config['buildPack'] === 'dockercompose') {
            $policy = [];
            if (! empty($config['resources'])) {
                $policy = ['budget' => app(StackResources::class)->validate($config['resources']), 'environment' => app(StackResources::class)->environment($app)];
            }
            if (! empty($config['catalog'])) {
                $policy['expected'] = app(StackCatalog::class)->compose($config['catalog'], $config['databaseMode']);
            }
            $result = $this->validateCompose($content, $app->port, $policy);
            $directory = dirname($path);
            foreach ($result['dockerfiles'] as $dockerfilePath) {
                $repositoryPath = $directory === '.' ? $dockerfilePath : $directory.'/'.$dockerfilePath;
                $dockerfile = $gitlab->file($app->project, $repositoryPath, $sha);
                abort_unless(is_string($dockerfile) && strlen($dockerfile) <= 131072 && ! str_contains($dockerfile, "\0"), 422, 'Dockerfile ontbreekt of is te groot.');
                $this->assertDockerfileFrontend($dockerfile);
            }

            return $result;
        }
        abort_unless($config['buildPack'] === 'dockerfile', 422);
        app(StackResources::class)->native($app);
        $this->assertDockerfileFrontend($content);

        return ['ok' => true, 'services' => 1, 'volumes' => [], 'images' => [['service' => 'app', 'reference' => null]]];
    }

    public function validateCompose(string $content, int $hostPort, array $policy = []): array
    {
        $process = new Process([config('olympra.stack_python'), resource_path('provisioning/validate-stack.py'), (string) $hostPort, json_encode($policy, JSON_THROW_ON_ERROR)]);
        $process->setInput($content)->setTimeout(10)->run();
        $result = json_decode($process->getOutput(), true);
        abort_unless($process->isSuccessful() && ($result['ok'] ?? false), 422, 'Compose afgewezen: '.($result['error'] ?? 'veiligheidscontrole mislukt.'));

        return $result;
    }

    public function assertDockerfileFrontend(string $dockerfile): void
    {
        abort_if(preg_match('/^\s*#\s*syntax\s*=/mi', $dockerfile), 422, 'Externe Dockerfile-frontends zijn niet toegestaan op een gedeelde host.');
    }
}
