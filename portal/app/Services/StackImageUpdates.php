<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

class StackImageUpdates
{
    private const REGISTRIES = [
        'docker.io' => ['registry-1.docker.io', 'https://auth.docker.io/token', 'registry.docker.io'],
        'ghcr.io' => ['ghcr.io', 'https://ghcr.io/token', 'ghcr.io'],
        'quay.io' => ['quay.io', null, null],
        'docker.n8n.io' => ['docker.n8n.io', 'https://auth.docker.io/token', 'registry.docker.io'],
    ];

    private const ACCEPT = 'application/vnd.oci.image.index.v1+json, application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.docker.distribution.manifest.v2+json';

    private const VERSION = '/^(v?)(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D';

    private const CHANNELS = ['stable', 'latest', 'main'];

    /**
     * @param  list<array{service: string, reference: string}>  $images
     * @param  list<array{service: string, reference: string, imageId?: string, repoDigests?: list<string>}>  $running
     * @return list<array{service: string, reference: string, state: string, candidate?: string, currentTag?: string}>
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
            if ($image['built'] ?? false) {
                $results[] = $result + ['state' => 'built'];

                continue;
            }
            if (! $source) {
                $results[] = $result + ['state' => 'unsupported'];

                continue;
            }

            try {
                $lookup = $lookups[$reference] ??= $this->lookup($source, $deadline);
                $results[] = $result + ($source['digest']
                    ? $lookup : $this->compare($source, $lookup, $image['service'], $running));
            } catch (\Exception) {
                $lookups[$reference] = ['state' => 'unknown'];
                $results[] = $result + ['state' => 'unknown'];
            }
        }

        return $results;
    }

    /** @return array{reference: string, digests: list<string>} */
    public function prepareUpdate(string $reference, string $tag, string $service, array $running): array
    {
        $source = $this->reference($reference);
        abort_unless($source, 422, 'Deze image-registry wordt niet ondersteund.');
        $deadline = microtime(true) + 18;
        try {
            $update = $this->lookup($source, $deadline);
            $comparison = $source['digest'] ? $update : $this->compare($source, $update, $service, $running);
            $available = $comparison['candidate'] ?? (($comparison['state'] === 'digest') ? ($comparison['currentTag'] ?? $source['tag']) : null);
            abort_unless($available === $tag, 409, 'De aangeboden image-update is gewijzigd. Controleer opnieuw.');
            if (in_array($source['registry'], ['docker.io', 'docker.n8n.io'], true)) {
                $url = 'https://hub.docker.com/v2/repositories/'.$source['repository'].'/tags/'.$tag;
                [$manifest] = $this->json($this->get($url, [], null, $deadline), $deadline);
                $digests = [$manifest['digest'] ?? '', ...array_column($manifest['images'] ?? [], 'digest')];
            } else {
                [$base, $token] = $this->registryAccess($source, $deadline);
                $digests = $this->manifestDigests($base, $tag, $token, $deadline);
            }
        } catch (HttpException $error) {
            throw $error;
        } catch (\Exception) {
            abort(502, 'De registry heeft het nieuwe image niet bevestigd. Probeer opnieuw.');
        }
        abort_unless(preg_match('/^sha256:[a-f0-9]{64}$/D', $digests[0] ?? '') && $digests[0] !== $source['digest'],
            409, 'De registry heeft geen nieuw image-digest bevestigd.');
        $pinned = $source['registry'].'/'.$source['repository'].':'.$tag.'@'.$digests[0];
        abort_unless(strlen($pinned) <= 255, 422, 'De vastgezette imageverwijzing is te lang.');

        return ['reference' => $pinned, 'digests' => array_values(array_filter($digests,
            fn ($digest): bool => is_string($digest) && (bool) preg_match('/^sha256:[a-f0-9]{64}$/D', $digest)))];
    }

    /** @return array{registry: string, repository: string, tag: ?string, digest: ?string}|null */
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

        return ['registry' => $registry, 'repository' => implode('/', $segments), 'digest' => $parts[3] ?? null,
            'tag' => ($parts[2] ?? '') !== '' ? $parts[2] : (isset($parts[3]) ? null : 'latest')];
    }

    /**
     * @param  array{registry: string, repository: string, tag: ?string, digest: ?string}  $source
     * @return array{state: string, candidate?: string, currentTag?: string, digests?: list<string>, configId?: string, complete?: bool}
     */
    private function lookup(array $source, float $deadline): array
    {
        if ($source['digest'] && $source['tag'] === null && in_array($source['registry'], ['docker.io', 'docker.n8n.io'], true)
            && substr_count($source['repository'], '/') === 1) {
            return $this->dockerHubDigest($source['repository'], $source['digest'], $deadline);
        }
        [$base, $token] = $this->registryAccess($source, $deadline);
        if ($source['digest']) {
            return $this->registryDigest($base, $token, $source['digest'], $source['tag'], $deadline);
        }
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

        if (preg_match(self::VERSION, $tag)) {
            try {
                [$tags, $result['complete']] = $this->tags($base, $token, $deadline);
                if ($candidate = $this->newerVersion($tag, $tags)) {
                    $result['candidate'] = $candidate;
                }
            } catch (\Exception) {
                $result['complete'] = false;
            }
        }

        return $result;
    }

    /**
     * @param  array{registry: string, repository: string, tag: ?string, digest: ?string}  $source
     * @return array{string, ?string}
     */
    private function registryAccess(array $source, float $deadline): array
    {
        [$host, $auth, $service] = self::REGISTRIES[$source['registry']];
        $scope = 'repository:'.$source['repository'].':pull';
        $token = $auth ? $this->json($this->get($auth, ['service' => $service, 'scope' => $scope], null, $deadline), $deadline)[0]['token'] ?? null : null;
        if ($auth && ! is_string($token)) {
            throw new \RuntimeException('Registry gaf geen toegang.');
        }

        return ['https://'.$host.'/v2/'.$source['repository'], $token];
    }

    /** @param list<string> $tags */
    private function newerVersion(string $tag, array $tags): ?string
    {
        preg_match(self::VERSION, $tag, $current);
        $candidate = $tag;
        foreach ($tags as $version) {
            if (preg_match(self::VERSION, $version, $parts) && $parts[1] === $current[1] && $parts[2] === $current[2]
                && ($current[2] !== '0' || $parts[3] === $current[3])
                && version_compare(ltrim($version, 'v'), ltrim($candidate, 'v'), '>')) {
                $candidate = $version;
            }
        }

        return $candidate === $tag ? null : $candidate;
    }

    /** @return array{state: string, currentTag?: string, candidate?: string} */
    private function dockerHubDigest(string $repository, string $digest, float $deadline): array
    {
        $base = 'https://hub.docker.com/v2/repositories/'.$repository.'/tags';
        $tags = [];
        $complete = false;
        $platforms = [];
        $key = $this->digestKey($base, $digest);
        $previous = Cache::get($key);
        for ($page = 1; $page <= 4; $page++) {
            [$list] = $this->json($this->get($base, ['page_size' => 100, 'page' => $page], null, $deadline), $deadline, 1048576);
            foreach ($list['results'] ?? [] as $row) {
                if (is_string($row['name'] ?? null) && preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}$/D', $row['name'])) {
                    $tags[$row['name']] = array_filter([$row['digest'] ?? null, ...array_column($row['images'] ?? [], 'digest')]);
                    if (preg_match(self::VERSION, $row['name'])) {
                        $platforms[$row['name']] = $this->platformSet($row['images'] ?? []);
                    }
                }
            }
            $complete = empty($list['next']) && isset($list['results']);
            // Preserve the distro and release line for pinned rolling tags.
            foreach ($tags as $tag => $digests) {
                if (preg_match('/^(?:alpine|ubuntu)-\d+\.\d+-latest$|^\d+-alpine$/D', $tag)
                    && ($previous === $tag || in_array($digest, $digests, true))) {
                    if (in_array($digest, $digests, true)) {
                        return $this->resolved($key, $tag, array_keys($tags), true);
                    }
                    if ($digests) {
                        return ['state' => 'digest', 'currentTag' => $tag];
                    }
                }
            }
            if ($complete || array_filter($tags, fn (array $digests, string $tag): bool => preg_match(self::VERSION, $tag) && in_array($digest, $digests, true), ARRAY_FILTER_USE_BOTH)) {
                break;
            }
        }
        $versions = $this->versionTags(array_keys($tags));
        foreach ([...$versions, ...self::CHANNELS] as $tag) {
            if (in_array($digest, $tags[$tag] ?? [], true)) {
                return $this->resolved($key, $tag, array_keys($tags), $complete);
            }
        }
        if (in_array($previous, self::CHANNELS, true) && isset($tags[$previous]) && $tags[$previous] !== []) {
            return ['state' => 'digest', 'currentTag' => $previous];
        }
        if (is_string($previous) && preg_match(self::VERSION, $previous)) {
            return $this->resolved($key, $previous, array_keys($tags), $complete);
        }

        // A republished OCI index can change only its attestations. Require a unique
        // version with exactly the same runnable manifests on every platform.
        if ($complete && array_filter($platforms)) {
            [$registry, $token] = $this->registryAccess(['registry' => 'docker.io', 'repository' => $repository], $deadline);
            [$index, $headers] = $this->json($this->get($registry.'/manifests/'.$digest, [], $token, $deadline), $deadline);
            $pinned = $this->platformSet($index['manifests'] ?? []);
            $matches = array_keys($platforms, $pinned, true);
            if ($headers['Docker-Content-Digest'] === $digest && $pinned && count($matches) === 1) {
                return $this->resolved($key, $matches[0], array_keys($tags), true);
            }
        }

        return ['state' => 'unknown'];
    }

    private function platformSet(array $images): array
    {
        $set = [];
        foreach ($images as $image) {
            $platform = $image['platform'] ?? $image;
            $os = $platform['os'] ?? '';
            $arch = $platform['architecture'] ?? '';
            if ($os === 'unknown' && $arch === 'unknown') {
                continue;
            }
            if (! $os || ! $arch || ! preg_match('/^sha256:[a-f0-9]{64}$/D', $image['digest'] ?? '')) {
                return [];
            }
            $set[] = $os.'/'.$arch.'/'.($platform['variant'] ?? '').'@'.$image['digest'];
        }
        sort($set);

        return $set;
    }

    /** @return array{state: string, currentTag?: string, candidate?: string} */
    private function registryDigest(string $base, ?string $token, string $digest, ?string $tag, float $deadline): array
    {
        $key = $this->digestKey($base, $digest);
        $previous = $tag ?? Cache::get($key);
        if (in_array($previous, self::CHANNELS, true) || ($tag && ! preg_match(self::VERSION, $tag))) {
            $digests = $this->manifestDigests($base, $previous, $token, $deadline);

            return ['state' => in_array($digest, $digests, true) ? 'current' : 'digest', 'currentTag' => $previous];
        }

        [$tags, $complete] = $this->tags($base, $token, $deadline);
        if (is_string($previous) && preg_match(self::VERSION, $previous)) {
            return $this->resolved($key, $previous, $tags, $complete);
        }
        $versions = array_slice($this->versionTags($tags), 0, 12);
        foreach ([...$versions, ...self::CHANNELS] as $candidate) {
            try {
                if (in_array($digest, $this->manifestDigests($base, $candidate, $token, $deadline), true)) {
                    return $this->resolved($key, $candidate, $tags, $complete);
                }
            } catch (\Exception) {
                if (microtime(true) >= $deadline) {
                    break;
                }
            }
        }

        return ['state' => 'unknown'];
    }

    /** @return list<string> */
    private function manifestDigests(string $base, string $tag, ?string $token, float $deadline): array
    {
        [$data, $headers] = $this->json($this->get($base.'/manifests/'.$tag, [], $token, $deadline), $deadline);
        $digest = $headers['Docker-Content-Digest'] ?? '';
        if (! preg_match('/^sha256:[a-f0-9]{64}$/D', $digest)) {
            throw new \RuntimeException('Manifestdigest ontbreekt.');
        }

        return [$digest, ...array_column($data['manifests'] ?? [], 'digest')];
    }

    /** @param list<string> $tags @return list<string> */
    private function versionTags(array $tags): array
    {
        $versions = array_values(array_filter($tags, fn (string $tag): bool => (bool) preg_match(self::VERSION, $tag)));
        usort($versions, fn (string $a, string $b): int => version_compare(ltrim($b, 'v'), ltrim($a, 'v')) ?: strcmp($a, $b));

        return $versions;
    }

    private function digestKey(string $base, string $digest): string
    {
        return 'stack-image-tag:'.hash('sha256', $base.'@'.$digest);
    }

    /** @param list<string> $tags @return array{state: string, currentTag: string, candidate?: string} */
    private function resolved(string $key, string $tag, array $tags, bool $complete): array
    {
        Cache::put($key, $tag, now()->addDays(90));
        $numeric = (bool) preg_match(self::VERSION, $tag);
        if ($numeric && ($candidate = $this->newerVersion($tag, $tags))) {
            return ['state' => 'version', 'currentTag' => $tag, 'candidate' => $candidate];
        }

        return ['state' => $complete || ! $numeric ? 'current' : 'no-newer', 'currentTag' => $tag];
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
     * @param  array{registry: string, repository: string, tag: ?string, digest: ?string}  $source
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
                return ['state' => 'digest', 'currentTag' => $source['tag']];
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
    private function json(Response $response, float $deadline, int $limit = 262144): array
    {
        $stream = $response->toPsrResponse()->getBody();
        try {
            if (! $response->successful()) {
                throw new \RuntimeException('Registry gaf geen bruikbaar antwoord.');
            }
            $json = '';
            while (! $stream->eof() && strlen($json) <= $limit) {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('Registry-controle heeft de tijdslimiet bereikt.');
                }
                $chunk = $stream->read(8192);
                if ($chunk === '') {
                    break;
                }
                $json .= $chunk;
            }
            $data = strlen($json) <= $limit ? json_decode($json, true) : null;
            if (! is_array($data)) {
                throw new \RuntimeException('Registry-antwoord was ongeldig.');
            }

            return [$data, ['Docker-Content-Digest' => $response->header('Docker-Content-Digest'), 'Link' => $response->header('Link')]];
        } finally {
            $stream->close();
        }
    }
}
