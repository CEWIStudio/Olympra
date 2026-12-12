<?php

namespace App\Services;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class DirectStack
{
    public function prepare(array $data, ?string $serverHost = null): array
    {
        try {
            if ($data['source'] === 'image') {
                $options = Yaml::parse($data['options'] ?? '{}', Yaml::PARSE_EXCEPTION_ON_ALIAS) ?? [];
                abort_unless(is_array($options) && ! array_key_exists('image', $options), 422, 'Gebruik een YAML-object voor containerinstellingen.');
                $compose = ['services' => ['app' => ['image' => $data['image'], ...$options]]];
                if (! empty($data['volumes'])) {
                    $compose['volumes'] = Yaml::parse($data['volumes'], Yaml::PARSE_EXCEPTION_ON_ALIAS);
                }
                $form = $data['imageConfig'] ?? [];
                $service = &$compose['services']['app'];
                if (! empty($form['ports'])) {
                    abort_if(array_key_exists('ports', $service), 422, 'Vul poorten in via de velden of via YAML.');
                    $service['ports'] = array_map(fn ($row) => $row['host'].':'.$row['container'], $form['ports']);
                }
                if (! empty($form['mounts'])) {
                    abort_if(array_key_exists('volumes', $service) || array_key_exists('volumes', $compose), 422, 'Vul volumes in via de velden of via YAML.');
                    foreach ($form['mounts'] as $mount) {
                        $compose['volumes'][$mount['name']] = [];
                        $service['volumes'][] = $mount['name'].':'.$mount['path'].($mount['readOnly'] ? ':ro' : '');
                    }
                }
                if (! empty($form['variables'])) {
                    abort_if(array_key_exists('environment', $service), 422, 'Vul variabelen in via de velden of via YAML.');
                    foreach ($form['variables'] as $variable) {
                        $service['environment'][$variable['name']] = $variable['value'] ?? '';
                    }
                }
                unset($service);
            } else {
                $compose = Yaml::parse($data['compose'], Yaml::PARSE_EXCEPTION_ON_ALIAS);
            }
        } catch (ParseException) {
            abort(422, 'De Compose-configuratie bevat ongeldige YAML.');
        }
        abort_unless(is_array($compose) && ! array_diff(array_keys($compose), ['services', 'volumes', 'networks'])
            && is_array($compose['services'] ?? null) && count($compose['services']) >= 1
            && count($compose['services']) <= 8, 422, 'Gebruik 1 tot 8 services en optionele benoemde volumes.');

        $discovery = (bool) ($data['dockerDiscovery'] ?? false);
        if (isset($data['automaticPort'])) {
            $mapping = $data['automaticPort'];
            abort_if($discovery || array_filter(array_column($compose['services'], 'ports')), 422,
                'Automatische hostpoort is beschikbaar voor een app zonder bestaande poortkoppelingen.');
            $service = $mapping['service'] ?? (count($compose['services']) === 1 ? array_key_first($compose['services']) : null);
            abort_unless(is_string($service) && is_array($compose['services'][$service] ?? null), 422,
                'Kies de Compose-service die de containerpoort gebruikt.');
            $compose['services'][$service]['ports'] = [$mapping['host'].':'.$mapping['container']];
        }
        if ($discovery) {
            abort_unless($data['source'] === 'compose', 422, 'Docker-detectie is alleen beschikbaar voor Compose.');
            $this->prepareTraefik($compose);
        }
        $networks = $compose['networks'] ?? [];
        abort_unless(is_array($networks) && count($networks) <= 8, 422, 'Gebruik maximaal acht stacknetwerken.');
        foreach ($networks as $name => $settings) {
            abort_unless(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,62}$/D', (string) $name)
                && ($settings === null || $settings === []), 422, 'Gebruik stacknetwerken zonder externe naam of driveropties.');
        }
        unset($compose['networks']);
        if ($networks) {
            $compose['networks'] = array_map(fn () => (object) [], $networks);
        }
        $requiredSecrets = [];
        $volumes = $compose['volumes'] ?? [];
        abort_unless(is_array($volumes) && count($volumes) <= 16, 422, 'Gebruik maximaal 16 benoemde volumes.');
        foreach ($volumes as $name => $settings) {
            abort_unless(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D', (string) $name)
                && ($settings === null || $settings === []), 422, 'Gebruik volumes zonder externe naam of driveropties.');
        }
        unset($compose['volumes']);
        if ($volumes) {
            $compose['volumes'] = array_map(fn () => (object) [], $volumes);
        }
        $budget = app(StackResources::class)->validate($data['resources'] ?? ['memoryMiB' => 1536, 'cpus' => 2, 'pids' => 384]);
        $count = count($compose['services']) + (int) $discovery;
        $limits = app(StackResources::class)->validate([
            'memoryMiB' => intdiv($budget['memoryMiB'], $count),
            'cpus' => floor($budget['cpus'] * 100 / $count) / 100,
            'pids' => intdiv($budget['pids'], $count),
        ], $budget);
        $hasDnsPair = false;
        $ports = [];
        $images = [];
        foreach ($compose['services'] as $name => &$service) {
            abort_unless(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D', (string) $name)
                && is_array($service) && ! array_diff(array_keys($service), ['image', 'command', 'environment', 'ports', 'volumes', 'restart', 'depends_on', 'expose', 'healthcheck', 'read_only', 'user', 'init', 'networks']),
                422, 'Een service bevat ongeldige of niet-ondersteunde velden.');
            if (array_key_exists('networks', $service)) {
                abort_unless(is_array($service['networks']) && array_is_list($service['networks']), 422, 'Geef de stacknetwerken op als lijst.');
                foreach ($service['networks'] as $network) {
                    abort_unless(is_string($network) && array_key_exists($network, $networks), 422, 'Verwijs alleen naar netwerken van deze stack.');
                }
            }
            if ($data['source'] === 'compose' && is_array($service['environment'] ?? null)) {
                foreach ($service['environment'] as $key => &$value) {
                    if (is_string($value) && preg_match('/^\${([A-Za-z_][A-Za-z0-9_]{0,99}):\?[^}\r\n]*}$/D', $value, $matches)) {
                        abort_unless(is_string($key) && ! preg_match('/^(?:COMPOSE_|DOCKER_|COOLIFY_|OLYMPRA_|SERVICE_)/i', $matches[1]),
                            422, 'Gebruik een eigen variabelenaam voor stackgeheimen en definieer deze via een YAML-object.');
                        $requiredSecrets[$matches[1]] = true;
                        $value = '${'.$matches[1].':?}';
                    }
                }
                unset($value);
            }
            $image = $service['image'] ?? null;
            abort_unless(is_string($image) && strlen($image) <= 255
                && preg_match('~^(?:[a-z0-9][a-z0-9.-]*(?::[0-9]{1,5})?/)?(?:[a-z0-9]+(?:[._-]+[a-z0-9]+)*/)*[a-z0-9]+(?:[._-]+[a-z0-9]+)*(?::[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}|@sha256:[0-9a-f]{64})$~D', $image),
                422, 'Geef elke service een image met versietag of SHA256-digest.');
            foreach (['ports', 'volumes'] as $key) {
                abort_if(isset($service[$key]) && (! is_array($service[$key]) || ! array_is_list($service[$key])), 422, 'Gebruik een lijst voor poorten en volumes.');
            }
            $dns = [];
            foreach ($service['ports'] ?? [] as $mapping) {
                if (is_string($mapping) && preg_match('~^([0-9.]+):53:53/(tcp|udp)$~D', $mapping, $binding)) {
                    abort_unless($data['source'] === 'compose' && $binding[1] === $serverHost
                        && filter_var($serverHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                        && ! isset($dns[$binding[2]]) && ! isset($ports[53]), 422, 'Bind DNS alleen aan het IPv4-adres van de deploymenthost.');
                    $dns[$binding[2]] = true;
                    continue;
                }
                abort_unless(is_string($mapping) && preg_match('/^([1-9][0-9]{0,4}):([1-9][0-9]{0,4})(?:\/tcp)?$/D', $mapping, $match)
                    && (int) $match[1] <= 65535 && (int) $match[2] <= 65535, 422, 'Gebruik voor TCP-poorten de vorm HOSTPOORT:CONTAINERPOORT.');
                $port = (int) $match[1];
                abort_if(isset($ports[$port]), 422, 'Een hostpoort komt meer dan één keer voor.');
                $ports[$port] = (int) $match[2];
            }
            if ($dns) {
                abort_unless(count($dns) === 2 && ! isset($ports[53]), 422, 'Gebruik voor DNS op dezelfde service zowel TCP als UDP op poort 53.');
                $hasDnsPair = true;
                $ports[53] = 53;
            }
            foreach ($service['volumes'] ?? [] as $mount) {
                abort_unless(is_string($mount) && preg_match('~^([A-Za-z0-9_.-]+):(/[A-Za-z0-9_./-]+)(?::ro)?$~D', $mount, $match)
                    && array_key_exists($match[1], $volumes) && ! in_array('..', explode('/', $match[2]), true)
                    && ! preg_match('~/(?:docker|containerd|podman)\.sock/?$~D', $match[2]), 422, 'Koppel alleen benoemde volumes aan een absoluut containerpad.');
            }
            $service['mem_limit'] = $limits['memoryMiB'].'m';
            $service['cpus'] = $limits['cpus'];
            $service['pids_limit'] = $limits['pids'];
            $images[] = ['service' => $name, 'reference' => $image];
        }
        unset($service);
        if (isset($ports[53]) && count($ports) > 1) {
            abort_unless($hasDnsPair, 422, 'Combineer poort 53 alleen met een volledige DNS-binding.');
            $ports = array_diff_key($ports, [53 => true]) + [53 => $ports[53]];
        }
        abort_if(count($ports) > 8, 422, 'Gebruik maximaal acht hostpoorten.');

        if ($discovery) {
            $containerSocket = '/run/olympra-docker/docker.sock';
            $compose['volumes']['olympra-docker-api'] = (object) [];
            $compose['services']['traefik']['volumes'][] = 'olympra-docker-api:/run/olympra-docker:ro';
            $compose['services']['traefik']['command'][] = '--providers.docker.endpoint=unix://'.$containerSocket;
            $compose['services']['traefik']['depends_on'][] = 'olympra-docker-api';
            $proxyImage = 'haproxy@sha256:7816a9801a6846b912bc37e48529808e2fa87c3c47992441940f68e393ebcfeb';
            $compose['services']['olympra-docker-api'] = [
                'image' => $proxyImage, 'user' => '0:0', 'restart' => 'unless-stopped',
                'entrypoint' => ['/bin/sh', '-ec'],
                'command' => [<<<'SH'
                    cat >/tmp/olympra-haproxy.cfg <<'CFG'
                    defaults
                      mode http
                      timeout connect 5s
                      timeout client 1h
                      timeout server 1h
                    frontend docker
                      bind /run/olympra-docker/docker.sock mode 660
                      acl read_method method GET HEAD
                      acl discovery_path path_reg ^(/v[0-9]+\.[0-9]+)?/(_ping|version|events|containers/json|containers/[0-9a-f]+/json)$
                      http-request deny unless read_method discovery_path
                      default_backend daemon
                    backend daemon
                      server docker /var/run/docker.sock
                    CFG
                    exec haproxy -db -f /tmp/olympra-haproxy.cfg
                    SH],
                'volumes' => ['/var/run/docker.sock:/var/run/docker.sock:ro', 'olympra-docker-api:/run/olympra-docker'],
                'mem_limit' => $limits['memoryMiB'].'m', 'cpus' => $limits['cpus'], 'pids_limit' => $limits['pids'],
            ];
            $images[] = ['service' => 'olympra-docker-api', 'reference' => $proxyImage];
        }
        $secrets = array_column($data['composeSecrets'] ?? [], 'value', 'key');
        abort_if(array_diff_key($secrets, $requiredSecrets), 422, 'Gebruik elk geheim als verplichte omgevingsvariabele in Compose.');
        $missing = array_keys(array_diff_key($requiredSecrets, $secrets));
        abort_if($missing, 422, 'Vul de verplichte geheimen in: '.implode(', ', $missing).'.');

        return ['compose' => json_encode($compose, JSON_THROW_ON_ERROR), 'ports' => $ports, 'images' => $images,
            'volumes' => array_keys($compose['volumes'] ?? []), 'resources' => $budget, 'composeSecrets' => $secrets];
    }

    private function prepareTraefik(array &$compose): void
    {
        $traefik = &$compose['services']['traefik'];
        abort_unless(count($compose['services']) === 2 && is_array($traefik)
            && is_array($compose['services']['cloudflared'] ?? null)
            && preg_match('/^traefik:v3\.[0-9]+(?:\.[0-9]+)?$/D', (string) ($traefik['image'] ?? ''))
            && preg_match('~^cloudflare/cloudflared:[0-9]+\.[0-9]+\.[0-9]+$~D', (string) ($compose['services']['cloudflared']['image'] ?? '')),
            422, 'Gebruik Docker-detectie met uitsluitend de officiële Traefik- en cloudflared-images.');
        abort_unless(! array_key_exists('olympra-docker-api', is_array($compose['volumes'] ?? null) ? $compose['volumes'] : [])
            && ($traefik['networks'] ?? null) === ['proxy']
            && ($compose['services']['cloudflared']['networks'] ?? null) === ['proxy']
            && in_array($compose['networks'] ?? null, [['proxy' => ['name' => 'traefik-proxy']], ['proxy' => []], ['proxy' => null]], true)
            && ! isset($traefik['depends_on']),
            422, 'Gebruik het proxy-netwerk voor Traefik en cloudflared en laat Olympra de Docker-verbinding instellen.');
        $commands = $traefik['command'] ?? [];
        abort_unless(is_array($commands) && array_is_list($commands)
            && ! array_diff($commands, ['--entrypoints.web.address=:80', '--providers.docker=true',
                '--providers.docker.exposedbydefault=false', '--providers.docker.network=traefik-proxy']),
            422, 'Gebruik de ondersteunde Traefik-opties voor Docker-detectie.');
        $traefik['command'] = ['--entrypoints.web.address=:80', '--providers.docker=true', '--providers.docker.exposedbydefault=false'];
        abort_if(isset($traefik['user']) && ! in_array($traefik['user'], ['0', '0:0'], true),
            422, 'Traefik heeft voor deze socketproxy de standaard containergebruiker nodig.');
        if (($traefik['volumes'] ?? null) === ['/var/run/docker.sock:/var/run/docker.sock:ro']) {
            unset($traefik['volumes']);
        }
        $compose['networks']['proxy'] = [];
    }
}
