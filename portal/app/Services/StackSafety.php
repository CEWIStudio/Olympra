<?php

namespace App\Services;

use App\Models\Application;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Parser;

class StackSafety
{
    public function summarize(string $content, string $buildPack, array $selectedProfiles = []): array
    {
        abort_if(strlen($content) > 131072 || str_contains($content, "\0"), 422, 'Het buildbestand ontbreekt of is te groot.');
        if ($buildPack === 'dockerfile') {
            abort_if($selectedProfiles, 422, 'Compose-profielen zijn alleen beschikbaar bij Docker Compose.');
            preg_match_all('/^\h*FROM\h+(?:--platform=\S+\h+)?([A-Za-z0-9_.\/:@-]+)(?=\s|$)/mi', $content, $images);

            return ['buildPack' => $buildPack, 'baseImages' => array_slice(array_values(array_unique($images[1])), 0, 30)];
        }
        try {
            $compose = (new Parser(maxNestingLevel: 32, maxAliasesForCollections: 32))->parse($content);
        } catch (ParseException) {
            abort(422, 'Het Compose-bestand bevat ongeldige YAML.');
        }
        abort_unless(is_array($compose['services'] ?? null) && $compose['services'], 422, 'Dit Compose-bestand bevat geen services.');
        abort_if(count($compose['services']) > 50, 422, 'Dit Compose-bestand bevat te veel services voor de voorvertoning.');
        $services = [];
        $ports = [];
        $profiles = [];
        $agentosOrigin = false;
        foreach ($compose['services'] as $name => $service) {
            abort_unless(preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$/D', (string) $name) && is_array($service), 422, 'Een Compose-service is ongeldig.');
            $image = $service['image'] ?? null;
            $databaseEngine = null;
            if (is_string($image) && preg_match('~^(?:(?:docker\.io/)?library/)?(postgres|mysql|mariadb)(?:[:@]|$)~i', $image, $match)) {
                $databaseEngine = strtolower($match[1]) === 'postgres' ? 'pgsql' : 'mysql';
            }
            $serviceProfiles = $service['profiles'] ?? [];
            abort_unless(is_array($serviceProfiles) && array_is_list($serviceProfiles), 422, 'Ongeldige Compose-profielen.');
            foreach ($serviceProfiles as $profile) {
                abort_unless(is_string($profile) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{1,63}$/D', $profile), 422, 'Ongeldige Compose-profielnaam.');
                $profiles[$profile][] = (string) $name;
            }
            $active = ! $serviceProfiles || (bool) array_intersect($serviceProfiles, $selectedProfiles);
            $environment = $service['environment'] ?? [];
            $origin = is_array($environment) ? ($environment['AGENTOS_ORIGIN'] ?? null) : null;
            $agentosOrigin = $agentosOrigin || ($active && is_string($origin) && preg_match('/^\$\{AGENTOS_ORIGIN(?::[-?][^}]*)?\}$/D', $origin));
            if ($active) {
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
                'envFile' => isset($service['env_file']), 'optional' => (bool) $serviceProfiles, 'active' => $active, 'databaseEngine' => $databaseEngine];
        }
        abort_if(array_diff($selectedProfiles, array_keys($profiles)), 422, 'Een gekozen Compose-profiel bestaat niet in dit bestand.');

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
            'composeProfiles' => array_map(fn ($name, $members) => ['name' => (string) $name, 'services' => $members], array_keys($profiles), array_values($profiles)),
            'agentosOrigin' => $agentosOrigin,
            'agentosDashboard' => $agentosOrigin && ($compose['services']['app']['build']['context'] ?? null) === '.'
                && ($compose['services']['app']['build']['dockerfile'] ?? null) === 'App/Dockerfile'
                && ($compose['services']['app']['ports'] ?? null) === ['127.0.0.1:8788:8788']
                && empty($compose['services']['app']['profiles']) && empty($compose['services']['app']['depends_on']),
            'composeName' => is_string($compose['name'] ?? null) ? $compose['name'] : null,
            'containerPorts' => array_keys($ports),
            'includesOtherFiles' => isset($compose['include']) || array_any($compose['services'], fn ($service) => isset($service['extends']))];
    }

    public function verify(Application $app, string $sha, GitLab|GitHubRepository|null $repository = null, ?string $content = null): array
    {
        $config = $app->provider_data;
        $repository ??= GitLab::forApplication($app);
        $path = ltrim($config['path'], '/');
        $content ??= $repository->file($app->project, $path, $sha);
        abort_unless(is_string($content) && strlen($content) <= 131072 && ! str_contains($content, "\0"), 422, 'Het buildbestand ontbreekt of is te groot.');
        if ($config['buildPack'] === 'dockercompose') {
            $summary = $this->summarize($content, $config['buildPack'], $config['composeProfiles'] ?? []);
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
                $dockerfile = $repository->file($app->project, $repositoryPath, $sha);
                abort_unless(is_string($dockerfile) && strlen($dockerfile) <= 131072 && ! str_contains($dockerfile, "\0"), 422, 'Dockerfile ontbreekt of is te groot.');
                $this->assertDockerfileFrontend($dockerfile);
            }

            return [...$result, 'agentosOrigin' => $summary['agentosOrigin']];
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
