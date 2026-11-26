<?php

namespace App\Services;

use InvalidArgumentException;

class CentralPostgresCompose
{
    public function prepare(array $compose, string $database): array
    {
        $services = $compose['services'] ?? [];
        $local = $services[$database] ?? null;
        $image = $local['image'] ?? null;
        if (! is_string($image) || ! preg_match('~^(?:(?:docker\.io/)?library/)?postgres(?:[:@]|$)~i', $image)
            || isset($local['profiles']) || isset($compose['include'])) {
            throw new InvalidArgumentException('Gebruik een direct gedefinieerde PostgreSQL-service zonder profiel of externe Compose-bestanden.');
        }

        unset($services[$database]);
        $consumers = [];
        foreach ($services as $name => &$service) {
            if (! is_array($service) || isset($service['extends']) || isset($service['env_file'])) {
                throw new InvalidArgumentException('Een service gebruikt een externe of ongeldige definitie.');
            }
            $environment = $service['environment'] ?? [];
            if (! is_array($environment)) {
                throw new InvalidArgumentException('Een service heeft geen geldige omgevingsvariabelen.');
            }
            $usesList = array_is_list($environment);
            $seenKeys = [];
            foreach ($environment as $position => $value) {
                $key = $position;
                if ($usesList && is_string($value)) {
                    [$key, $value] = array_pad(explode('=', $value, 2), 2, null);
                }
                if (is_string($key) && isset($seenKeys[$key])) {
                    throw new InvalidArgumentException('Een service bevat een dubbele omgevingsvariabele.');
                }
                if (is_string($key)) {
                    $seenKeys[$key] = true;
                }
                if (! is_string($key) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,99}$/D', $key)
                    || ! is_string($value) || ! preg_match('~^postgres(?:ql)?://[^\r\n]*@'.preg_quote($database, '~').'(?::[0-9]+)?/[^\r\n]+$~iD', $value)) {
                    continue;
                }
                $consumers[$name][] = $key;
                if ($usesList) {
                    $service['environment'][$position] = $key.'=${OLYMPRA_CENTRAL_DATABASE_URL:?}';
                } else {
                    $service['environment'][$key] = '${OLYMPRA_CENTRAL_DATABASE_URL:?}';
                }
            }
            if (isset($service['depends_on']) && is_array($service['depends_on'])) {
                $dependencies = $service['depends_on'];
                if (array_is_list($dependencies)) {
                    $service['depends_on'] = array_values(array_filter($dependencies, fn ($dependency) => $dependency !== $database));
                } else {
                    unset($service['depends_on'][$database]);
                }
                if ($service['depends_on'] === []) {
                    unset($service['depends_on']);
                }
            }
            if ($this->references($service, $database)) {
                throw new InvalidArgumentException('Een service verwijst nog naar de lokale database. Controleer de omgevingsvariabelen, mounts en startcommando’s.');
            }
        }
        unset($service);
        if ($consumers === []) {
            throw new InvalidArgumentException('Geen directe PostgreSQL-verbindings-URL naar deze service gevonden.');
        }
        $compose['services'] = $services;

        return ['compose' => $compose, 'database' => $database, 'consumers' => $consumers];
    }

    private function references(mixed $value, string $database): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->references($item, $database)) {
                    return true;
                }
            }

            return false;
        }

        return is_string($value) && preg_match('~(?:^|[@=:/\s])'.preg_quote($database, '~').'(?=$|[:/?#\s])~i', $value) === 1;
    }
}
