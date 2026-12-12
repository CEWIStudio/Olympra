<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\StackMove;
use App\Models\StackRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StackRouting
{
    public function settings(string $edge = 'default'): array
    {
        $stored = Setting::current();
        $values = $edge === 'default' ? ($stored['routing'] ?? []) : ($stored['routingEdges'][$edge] ?? []);

        return array_replace(['enabled' => false, 'host' => '', 'port' => 22, 'hostKey' => '', 'entryPoint' => 'olympra', 'internalEntryPoint' => 'olympra-internal', 'internalPort' => 8089, 'internalScheme' => 'http', 'allowExternal' => false, 'baseDomain' => '',
            'cloudflareReady' => false, 'verified' => ''], $values);
    }

    public function edgeFor(?string $environment): string
    {
        return Setting::current()['routingAssignments'][$environment ?? 'test'] ?? 'default';
    }

    public function environmentFor(Application $app): string
    {
        return ManagedServer::findOrFail($app->server_id)->coolify['environment'] ?? 'test';
    }

    public function hasRoutes(string $environment): bool
    {
        $routed = Application::whereIn('id', StackRoute::query()->select('application_id'));
        $ids = $routed->pluck('server_id')->merge(StackMove::whereIn('application_id', $routed->select('id'))
            ->whereNotIn('state', ['planned', 'completed', 'cancelled'])->pluck('target_id'))->unique();

        return ManagedServer::whereIn('id', $ids)->get()->contains(fn ($server) => ($server->coolify['environment'] ?? 'test') === $environment);
    }

    public function fingerprint(array $settings): string
    {
        $keys = ['host', 'port', 'hostKey', 'entryPoint', 'internalEntryPoint', 'internalPort', 'internalScheme', 'baseDomain'];
        if (! empty($settings['externalOnly'])) {
            array_push($keys, 'externalOnly', 'externalPort');
        }

        return hash('sha256', json_encode(array_map(fn ($key) => (string) ($settings[$key] ?? ''), $keys), JSON_THROW_ON_ERROR));
    }

    public function active(bool $external = false, ?string $environment = null): array
    {
        $settings = $this->settings($this->edgeFor($environment));
        abort_if($external && $environment === 'test' && ! empty($settings['publishOnProductionMove']), 422, 'Test is uitsluitend intern bereikbaar. Verhuis naar Productie om extern te publiceren.');
        abort_unless($settings['enabled'] && (! $external || ($settings['allowExternal'] && $settings['cloudflareReady'])) && hash_equals($settings['verified'], $this->fingerprint($settings)), 422,
            'Test en activeer eerst centrale domeinroutering. Extern vereist ook toestemming en een bevestigde Cloudflare-wildcard.');

        return $settings;
    }

    public function domain(string $domain, string $exposure = 'internal', ?string $environment = null): string
    {
        $settings = $this->active($exposure === 'external', $environment);
        abort_unless(in_array($exposure, ['internal', 'external'], true), 422);
        $domain = strtolower(trim($domain));
        abort_unless(strlen($domain) <= 253 && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.'.preg_quote($settings['baseDomain'], '/').'$/D', $domain), 422,
            'Kies één geldige subdomeinnaam onder '.$settings['baseDomain'].'.');
        $verifiedHostname = $settings['cloudflare']['hostname'] ?? null;
        abort_if($exposure === 'external' && $verifiedHostname !== null && $domain !== $verifiedHostname, 422,
            'Deze Traefik-koppeling is extern alleen bevestigd voor '.$verifiedHostname.'.');

        return $domain;
    }

    public function supportsDirectStack(Application $app): bool
    {
        $ports = $app->provider_data['ports'] ?? [];

        return count(array_diff_key($ports, [53 => true])) === 1 && isset($ports[$app->port]) && $app->port >= 20000 && $app->port <= 40000;
    }

    public function reserve(Application $app, string $domain, string $exposure = 'internal'): StackRoute
    {
        $domain = $this->domain($domain, $exposure, $this->environmentFor($app));
        $current = StackRoute::find($app->id);
        abort_if($current && $current->domain !== $domain, 409, 'Dit domein is al vastgelegd. Domeinvervanging vraagt een afzonderlijke migratie.');
        abort_if(StackRoute::where('domain', $domain)->where('application_id', '!=', $app->id)->exists(), 409, 'Dit domein is al aan een andere stack toegewezen.');

        if ($current) {
            if ($current->exposure !== $exposure) {
                $current->update(['exposure' => $exposure, 'state' => 'pending']);
            }

            return $current;
        }

        return StackRoute::create(['application_id' => $app->id, 'domain' => $domain, 'exposure' => $exposure]);
    }

    public function shape(Application $app): ?array
    {
        $route = StackRoute::find($app->id);

        if (! $route) {
            return null;
        }
        $settings = $this->settings($this->edgeFor($this->environmentFor($app)));
        $url = $route->exposure === 'external' ? 'https://'.$route->domain
            : (empty($settings['externalOnly']) ? $settings['internalScheme'].'://'.$route->domain.($settings['internalScheme'] === 'https' && (int) $settings['internalPort'] === 443 ? '' : ':'.$settings['internalPort']) : null);

        return ['domain' => $route->domain, 'url' => $url, 'exposure' => $route->exposure, 'appliedExposure' => $route->applied_exposure, 'state' => $route->state,
            'updatedAt' => $route->updated_at->toIso8601String()];
    }

    public function internalTest(ManagedServer $server): bool
    {
        return ($server->coolify['environment'] ?? 'test') === 'test'
            && ! empty($this->settings($this->edgeFor('test'))['publishOnProductionMove']);
    }

    public function moveExposure(Application $app, ManagedServer $target): ?string
    {
        $route = StackRoute::find($app->id);
        $source = $this->environmentFor($app);
        $destination = $target->coolify['environment'] ?? 'test';
        $settings = $this->settings($this->edgeFor($destination));
        if (empty($settings['publishOnProductionMove'])) {
            return $route?->exposure;
        }
        if ($source === 'test' && $destination === 'productie') {
            abort_unless($route, 422, 'Koppel eerst een intern testdomein aan deze stack.');

            return 'external';
        }

        return $route && $destination === 'test' ? 'internal' : $route?->exposure;
    }

    public function assertMoveEdge(Application $app, ManagedServer $target): void
    {
        $exposure = $this->moveExposure($app, $target);
        if ($route = StackRoute::find($app->id)) {
            $environment = $this->environmentFor($app);
            abort_unless($this->edgeFor($environment) === $this->edgeFor($target->coolify['environment'] ?? 'test'), 409,
                'De doelomgeving gebruikt een andere Traefik-koppeling. Voor dit domein is eerst een afzonderlijke routemigratie nodig.');
            $this->domain($route->domain, $exposure, $target->coolify['environment'] ?? 'test');
        }
    }

    public function withdraw(Application $app): void
    {
        Cache::lock('edge-routing-write', 60)->block(2, function () use ($app): void {
            $route = StackRoute::find($app->id);
            if (! $route || $route->state === 'withdrawn') {
                return;
            }
            if ($route->sequence === 0) {
                $route->update(['state' => 'withdrawn']);

                return;
            }
            $settings = $this->settings($this->edgeFor($this->environmentFor($app)));
            abort_unless(hash_equals($settings['verified'], $this->fingerprint($settings)), 409, 'Bevestig de oorspronkelijke Traefik-koppeling voordat je de route intrekt.');
            $route->update(['sequence' => $route->state === 'withdrawing' ? $route->sequence : $route->sequence + 1, 'state' => 'withdrawing']);
            $payload = ['action' => 'withdraw', 'stack' => $app->id, 'sequence' => $route->sequence,
                'domain' => $route->domain, 'host' => $route->applied_host ?? ManagedServer::findOrFail($app->server_id)->host,
                'port' => $app->port, 'exposure' => $route->exposure];
            $result = app(RoutingTransport::class)->send($settings, $payload);
            abort_unless(($result['stack'] ?? null) === $app->id && ($result['sequence'] ?? null) === $route->sequence
                && ($result['checksum'] ?? '') === hash('sha256', "{\"http\":{}}\n"), 502, 'Traefik heeft het intrekken van de route niet bevestigd.');
            $route->update(['state' => 'withdrawn', 'applied_exposure' => null, 'applied_host' => null, 'checksum' => $result['checksum']]);
        });
    }

    public function apply(Application $app, ?ManagedServer $target = null, ?StackMove $cutover = null, bool $restoreSource = false, bool $firstPublication = false): void
    {
        if (! StackRoute::find($app->id)) {
            abort_if(isset($cutover?->plan['routeCutover']), 409, 'De vastgelegde route ontbreekt. Controleer de route voordat je verdergaat.');

            return;
        }
        Cache::lock('edge-routing-write', 60)->block(2, function () use ($app, $target, $cutover, $restoreSource, $firstPublication): void {
            abort_if(! empty(Application::findOrFail($app->id)->provider_data['deleting']), 409, 'De stack wordt verwijderd.');
            if ($firstPublication) {
                $current = Application::find($app->id);
                $route = StackRoute::find($app->id);
                if (! $current || $current->server_id !== $app->server_id || $current->provider_uuid !== $app->provider_uuid
                    || ! $route || $route->state !== 'pending' || $route->sequence > 0
                    || Deployment::where('application_id', $app->id)->whereIn('state', ['queued', 'running', 'submitted'])->exists()
                    || StackMove::where('application_id', $app->id)->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists()) {
                    return;
                }
            }
            abort_if($cutover === null && StackMove::where('application_id', $app->id)->whereIn('state', ['finalizing_route', 'recovering_source', 'verifying_source'])->exists(),
                409, 'Rond eerst de onderbroken routewissel van deze verhuizing af.');
            $server = $target ?? ManagedServer::findOrFail(Application::findOrFail($app->id)->server_id);
            $route = StackRoute::findOrFail($app->id);
            abort_if(in_array($route->state, ['withdrawing', 'withdrawn'], true), 409, 'De stackroute wordt verwijderd.');
            $environment = $server->coolify['environment'] ?? 'test';
            $exposure = $route->exposure;
            if ($restoreSource) {
                $exposure = $cutover?->plan['routeCutover']['sourceExposure'] ?? $exposure;
            } elseif ($cutover !== null) {
                $this->assertMoveEdge($app, $server);
                $exposure = $this->moveExposure($app, $server);
            } else {
                $this->assertMoveEdge($app, $server);
            }
            $settings = $this->active($exposure === 'external', $environment);
            $this->domain($route->domain, $exposure, $environment);
            abort_unless(($server->coolify['state'] ?? '') === 'ready' && ($server->coolify['host'] ?? '') === $server->host, 409, 'Het routingdoel wijkt af van de bevestigde Coolify-host.');
            abort_unless(filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $app->port >= 20000 && $app->port <= 40000, 422, 'Ongeldig beheerd routingdoel.');
            $intent = $cutover?->plan['routeCutover'] ?? null;
            if ($restoreSource && $intent !== null) {
                abort_unless($intent['edge'] === $this->fingerprint($settings), 409, 'De bronstack is beschikbaar. Herstel de oorspronkelijke routing-edge om ook de route terug te zetten.');
                $intent = null;
            }
            $payload = ['action' => 'apply', 'stack' => $app->id, 'sequence' => $intent['payload']['sequence'] ?? $route->sequence + 1,
                'exposure' => $exposure, 'domain' => $route->domain, 'host' => $server->host, 'port' => $app->port];
            if ($intent !== null) {
                abort_unless($intent['payload'] === $payload && $route->sequence === $payload['sequence'] && $intent['edge'] === $this->fingerprint($settings),
                    409, 'De vastgelegde routewissel wijkt af van de huidige route of edge. Controleer de configuratie voordat je verdergaat.');
            } else {
                DB::transaction(function () use ($route, $cutover, $payload, $settings, $restoreSource): void {
                    $route->update(['sequence' => $payload['sequence'], 'state' => 'applying']);
                    if ($cutover !== null && ! $restoreSource) {
                        $cutover->update(['state' => 'finalizing_route', 'plan' => [...$cutover->plan, 'routeCutover' => ['sourceExposure' => $route->exposure, 'payload' => $payload, 'edge' => $this->fingerprint($settings)]]]);
                    }
                });
            }
            try {
                $result = app(RoutingTransport::class)->send($settings, $payload);
                abort_unless(($result['exposure'] ?? '') === $exposure && ($result['stack'] ?? '') === $app->id && ($result['sequence'] ?? null) === $route->sequence
                    && ($result['port'] ?? null) === $app->port && ($result['domain'] ?? '') === $route->domain && ($result['host'] ?? '') === $server->host
                    && preg_match('/^[a-f0-9]{64}$/D', $result['checksum'] ?? ''), 502, 'De routebevestiging wijkt af van de opdracht.');
                $route->update(['state' => 'configured', 'applied_host' => $server->host, 'exposure' => $exposure, 'applied_exposure' => $exposure, 'checksum' => $result['checksum']]);
            } catch (\Throwable $error) {
                $route->update(['state' => 'failed']);
                throw $error;
            }
        });
    }
}
