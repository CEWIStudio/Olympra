<?php

namespace App\Services;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class DirectStack
{
    public function prepare(array $data): array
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
        abort_unless(is_array($compose) && ! array_diff(array_keys($compose), ['services', 'volumes'])
            && is_array($compose['services'] ?? null) && count($compose['services']) >= 1
            && count($compose['services']) <= 8, 422, 'Gebruik 1 tot 8 services en optionele benoemde volumes.');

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
        $count = count($compose['services']);
        $limits = app(StackResources::class)->validate([
            'memoryMiB' => intdiv($budget['memoryMiB'], $count),
            'cpus' => floor($budget['cpus'] * 100 / $count) / 100,
            'pids' => intdiv($budget['pids'], $count),
        ], $budget);
        $ports = [];
        $images = [];
        foreach ($compose['services'] as $name => &$service) {
            abort_unless(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D', (string) $name)
                && is_array($service) && ! array_diff(array_keys($service), ['image', 'command', 'environment', 'ports', 'volumes', 'restart', 'depends_on', 'expose', 'healthcheck', 'read_only', 'user', 'init']),
                422, 'Een service bevat ongeldige of niet-ondersteunde velden.');
            $image = $service['image'] ?? null;
            abort_unless(is_string($image) && strlen($image) <= 255
                && preg_match('~^(?:[a-z0-9][a-z0-9.-]*(?::[0-9]{1,5})?/)?(?:[a-z0-9]+(?:[._-]+[a-z0-9]+)*/)*[a-z0-9]+(?:[._-]+[a-z0-9]+)*(?::[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}|@sha256:[0-9a-f]{64})$~D', $image),
                422, 'Geef elke service een image met versietag of SHA256-digest.');
            foreach (['ports', 'volumes'] as $key) {
                abort_if(isset($service[$key]) && (! is_array($service[$key]) || ! array_is_list($service[$key])), 422, 'Gebruik een lijst voor poorten en volumes.');
            }
            foreach ($service['ports'] ?? [] as $mapping) {
                abort_unless(is_string($mapping) && preg_match('/^([1-9][0-9]{0,4}):([1-9][0-9]{0,4})(?:\/tcp)?$/D', $mapping, $match)
                    && (int) $match[1] <= 65535 && (int) $match[2] <= 65535, 422, 'Gebruik voor TCP-poorten de vorm HOSTPOORT:CONTAINERPOORT.');
                $port = (int) $match[1];
                abort_if(isset($ports[$port]), 422, 'Een hostpoort komt meer dan één keer voor.');
                $ports[$port] = (int) $match[2];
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
        abort_if(count($ports) > 8, 422, 'Gebruik maximaal acht hostpoorten.');

        return ['compose' => json_encode($compose, JSON_THROW_ON_ERROR), 'ports' => $ports, 'images' => $images,
            'volumes' => array_keys($volumes), 'resources' => $budget];
    }
}
