<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class StackImageUpdates
{
    private const REGISTRIES = [
        'docker.io' => ['registry-1.docker.io', 'https://auth.docker.io/token', 'registry.docker.io'],
        'ghcr.io' => ['ghcr.io', 'https://ghcr.io/token', 'ghcr.io'],
        'quay.io' => ['quay.io', null, null],
        'docker.n8n.io' => ['docker.n8n.io', 'https://auth.docker.io/token', 'registry.docker.io'],
    ];

    private const ACCEPT = 'application/vnd.oci.image.index.v1+json, application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.docker.distribution.manifest.v2+json';

    /**
     * @param  list<array{service: string, reference: string}>  $images
     * @param  list<array{service: string, reference: string, imageId?: string, repoDigests?: list<string>}>  $running
     * @return list<array{service: string, reference: string, state: string, candidate?: string}>
     */
    public function check(array $images, array $running): array
    {
        $deadline = microtime(true) + 18;
        $results = [];
        $lookups = [];
        foreach ($images as $image) {
            $reference = $image['reference'];
            $source = $this->reference($reference);
            $result = ['service' => $image['service'], 'reference' => $reference];
            if (! $source) {
                $results[] = $result + ['state' => 'unsupported'];

                continue;
            }

            try {
                $lookup = $lookups[$reference] ??= $this->lookup($source, $deadline);
                $results[] = $result + $this->compare($source, $lookup, $image['service'], $running);
            } catch (\Exception) {
                $lookups[$reference] = ['state' => 'unknown'];
                $results[] = $result + ['state' => 'unknown'];
            }
        }

        return $results;
    }

    /** @return array{registry: string, repository: string, tag: ?string}|null */
    private function reference(string $reference): ?array
    {
        if (strlen($reference) > 255 || ! preg_match('~^([a-z0-9][a-z0-9._/-]*)(?::([a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}))?(?:@(sha256:[a-f0-9]{64}))?$~D', $reference, $parts)) {
            return null;
        }
        $segments = explode('/', $parts[1]);
        $registry = count($segments) > 1 && (str_contains($segments[0], '.') || $segments[0] === 'localhost')
            ? array_shift($segments) : 'docker.io';
        if (in_array($registry, ['index.docker.io', 'registry-1.docker.io'], true)) {
            $registry = 'docker.io';
        }
        if (! isset(self::REGISTRIES[$registry])) {
            return null;
        }
        foreach ($segments as $segment) {
            if (! preg_match('/^[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*$/D', $segment)) {
                return null;
            }
        }
        if ($registry === 'docker.io' && count($segments) === 1) {
            array_unshift($segments, 'library');
        }

        return ['registry' => $registry, 'repository' => implode('/', $segments),
            'tag' => ($parts[2] ?? '') !== '' ? $parts[2] : (isset($parts[3]) ? null : 'latest')];
    }

    /**
     * @param  array{registry: string, repository: string, tag: ?string}  $source
     * @return array{state: string, candidate?: string, digests?: list<string>, configId?: string, complete?: bool}
     */
    private function lookup(array $source, float $deadline): array
    {
        if ($source['tag'] === null) {
            return ['state' => 'pinned'];
        }
        [$host, $auth, $service] = self::REGISTRIES[$source['registry']];
        $scope = 'repository:'.$source['repository'].':pull';
        $token = $auth ? $this->json($this->get($auth, ['service' => $service, 'scope' => $scope], null, $deadline), $deadline)[0]['token'] ?? null : null;
        if ($auth && ! is_string($token)) {
            return ['state' => 'unknown'];
        }
        $base = 'https://'.$host.'/v2/'.$source['repository'];
        $tag = $source['tag'];
        [$manifest, $headers] = $this->json($this->get($base.'/manifests/'.$tag, [], $token, $deadline), $deadline);
        $digest = $headers['Docker-Content-Digest'] ?? null;
        if (! is_string($digest) || ! preg_match('/^sha256:[a-f0-9]{64}$/D', $digest)) {
            return ['state' => 'unknown'];
        }
        $result = ['state' => 'checked', 'digests' => [$digest], 'configId' => $manifest['config']['digest'] ?? '', 'complete' => true];
        foreach ($manifest['manifests'] ?? [] as $platform) {
            if (is_string($platform['digest'] ?? null)) {
                $result['digests'][] = $platform['digest'];
            }
        }

        if (preg_match('/^(v?)(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $tag, $current)) {
            try {
                $candidate = $tag;
                [$tags, $result['complete']] = $this->tags($base, $token, $deadline);
                foreach ($tags as $version) {
                    if (is_string($version) && preg_match('/^(v?)(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $version, $parts)
                        && $parts[1] === $current[1] && $parts[2] === $current[2]
                        && ($current[2] !== '0' || $parts[3] === $current[3])
                        && version_compare(ltrim($version, 'v'), ltrim($candidate, 'v'), '>')) {
                        $candidate = $version;
                    }
                }
                if ($candidate !== $tag) {
                    $result['candidate'] = $candidate;
                }
            } catch (\Exception) {
                $result['complete'] = false;
            }
        }

        return $result;
    }

    /** @return array{list<string>, bool} */
    private function tags(string $base, ?string $token, float $deadline): array
    {
        $tags = [];
        $query = ['n' => 1000];
        for ($page = 0; $page < 4; $page++) {
            [$list, $headers] = $this->json($this->get($base.'/tags/list', $query, $token, $deadline), $deadline);
            $batch = $list['tags'] ?? null;
            if (! is_array($batch) || ! array_is_list($batch)) {
                return [$tags, false];
            }
            $tags = [...$tags, ...array_filter($batch, 'is_string')];
            if (empty($headers['Link'])) {
                return [$tags, true];
            }
            $last = end($batch);
            if (! is_string($last) || ! preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}$/D', $last)
                || ($query['last'] ?? null) === $last) {
                break;
            }
            $query['last'] = $last;
        }

        return [$tags, false];
    }

    /**
     * @param  array{registry: string, repository: string, tag: ?string}  $source
     * @param  array{state: string, candidate?: string, digests?: list<string>, configId?: string, complete?: bool}  $lookup
     * @param  list<array{service: string, reference: string, imageId?: string, repoDigests?: list<string>}>  $running
     * @return array{state: string, candidate?: string}
     */
    private function compare(array $source, array $lookup, string $service, array $running): array
    {
        if ($lookup['state'] !== 'checked') {
            return ['state' => $lookup['state']];
        }
        if (isset($lookup['candidate'])) {
            return ['state' => 'version', 'candidate' => $lookup['candidate']];
        }

        $replicas = array_filter($running, fn (array $row): bool => $row['service'] === $service);
        $confirmed = $replicas !== [];
        foreach ($replicas as $replica) {
            $current = $this->reference($replica['reference']);
            if ($current !== $source) {
                $confirmed = false;

                continue;
            }

            $digests = [];
            foreach ($replica['repoDigests'] ?? [] as $value) {
                $parts = explode('@', $value, 2);
                $repository = $this->reference($parts[0]);
                if ($repository && $repository['registry'] === $source['registry'] && $repository['repository'] === $source['repository'] && isset($parts[1])) {
                    $digests[] = $parts[1];
                }
            }
            if (! empty($lookup['configId']) && $lookup['configId'] === ($replica['imageId'] ?? null)) {
                continue;
            }
            if ($digests === []) {
                $confirmed = false;
            } elseif (! array_intersect($digests, $lookup['digests'])) {
                return ['state' => 'digest'];
            }
        }

        return ['state' => $confirmed && $lookup['complete'] ? 'current' : 'unknown'];
    }

    /** @param array<string, string|int> $query */
    private function get(string $url, array $query, ?string $token, float $deadline): Response
    {
        $remaining = $deadline - microtime(true);
        if ($remaining < 0.1) {
            throw new \RuntimeException('Registry-controle heeft de tijdslimiet bereikt.');
        }

        return Http::connectTimeout(min(2, $remaining))->timeout(min(4, $remaining))->withoutRedirecting()
            ->withOptions(['stream' => true, 'read_timeout' => min(3, $remaining)])
            ->withHeaders(['Accept' => self::ACCEPT.', application/json', ...($token ? ['Authorization' => 'Bearer '.$token] : [])])
            ->get($url, $query);
    }

    /** @return array{0: array, 1: array{Docker-Content-Digest: ?string, Link: ?string}} */
    private function json(Response $response, float $deadline): array
    {
        $stream = $response->toPsrResponse()->getBody();
        try {
            if (! $response->successful()) {
                throw new \RuntimeException('Registry gaf geen bruikbaar antwoord.');
            }
            $json = '';
            while (! $stream->eof() && strlen($json) <= 262144) {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('Registry-controle heeft de tijdslimiet bereikt.');
                }
                $chunk = $stream->read(8192);
                if ($chunk === '') {
                    break;
                }
                $json .= $chunk;
            }
            $data = strlen($json) <= 262144 ? json_decode($json, true) : null;
            if (! is_array($data)) {
                throw new \RuntimeException('Registry-antwoord was ongeldig.');
            }

            return [$data, ['Docker-Content-Digest' => $response->header('Docker-Content-Digest'), 'Link' => $response->header('Link')]];
        } finally {
            $stream->close();
        }
    }
}
