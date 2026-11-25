<?php

namespace App\Services;

use App\Models\Application;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\StackMove;
use App\Models\StackRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StackRouting
{
    public function settings(): array
    {
        return array_replace(['enabled' => false, 'host' => '', 'port' => 22, 'hostKey' => '', 'entryPoint' => 'olympra', 'internalEntryPoint' => 'olympra-internal', 'internalPort' => 8089, 'internalScheme' => 'http', 'allowExternal' => false, 'baseDomain' => '',
            'cloudflareReady' => false, 'verified' => ''], Setting::current()['routing'] ?? []);
    }

    public function fingerprint(array $settings): string
    {
        return hash('sha256', json_encode(array_map(fn ($key) => (string) ($settings[$key] ?? ''), ['host', 'port', 'hostKey', 'entryPoint', 'internalEntryPoint', 'internalPort', 'internalScheme', 'baseDomain']), JSON_THROW_ON_ERROR));
    }

    public function active(bool $external = false): array
    {
        $settings = $this->settings();
        abort_unless($settings['enabled'] && (! $external || ($settings['allowExternal'] && $settings['cloudflareReady'])) && hash_equals($settings['verified'], $this->fingerprint($settings)), 422,
            'Test en activeer eerst centrale domeinroutering. Extern vereist ook toestemming en een bevestigde Cloudflare-wildcard.');

        return $settings;
    }

    public function domain(string $domain, string $exposure = 'internal'): string
    {
        $settings = $this->active($exposure === 'external');
        abort_unless(in_array($exposure, ['internal', 'external'], true), 422);
        $domain = strtolower(trim($domain));
        abort_unless(strlen($domain) <= 253 && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.'.preg_quote($settings['baseDomain'], '/').'$/D', $domain), 422,
            'Kies één geldige subdomeinnaam onder '.$settings['baseDomain'].'.');

        return $domain;
    }

    public function supportsDirectStack(Application $app): bool
    {
        $ports = $app->provider_data['ports'] ?? [];

        return count($ports) === 1 && isset($ports[$app->port]) && $app->port >= 20000 && $app->port <= 40000;
    }

    public function reserve(Application $app, string $domain, string $exposure = 'internal'): StackRoute
    {
        $domain = $this->domain($domain, $exposure);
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

        $settings = $this->settings();
        $url = $route ? ($route->exposure === 'external' ? 'https://'.$route->domain : $settings['internalScheme'].'://'.$route->domain.':'.$settings['internalPort']) : null;

        return $route ? ['domain' => $route->domain, 'url' => $url, 'exposure' => $route->exposure, 'appliedExposure' => $route->applied_exposure, 'state' => $route->state,
            'updatedAt' => $route->updated_at->toIso8601String()] : null;
    }

    public function apply(Application $app, ?ManagedServer $target = null, ?StackMove $cutover = null, bool $restoreSource = false): void
    {
        if (! StackRoute::find($app->id)) {
            abort_if(isset($cutover?->plan['routeCutover']), 409, 'De vastgelegde route ontbreekt. Controleer de route voordat je verdergaat.');

            return;
        }
        Cache::lock('edge-routing-write', 60)->block(2, function () use ($app, $target, $cutover, $restoreSource): void {
            abort_if($cutover === null && StackMove::where('application_id', $app->id)->whereIn('state', ['finalizing_route', 'recovering_source', 'verifying_source'])->exists(),
                409, 'Rond eerst de onderbroken routewissel van deze verhuizing af.');
            $server = $target ?? ManagedServer::findOrFail(Application::findOrFail($app->id)->server_id);
            $route = StackRoute::findOrFail($app->id);
            $settings = $this->active($route->exposure === 'external');
            $this->domain($route->domain, $route->exposure);
            abort_unless(($server->coolify['state'] ?? '') === 'ready' && ($server->coolify['host'] ?? '') === $server->host, 409, 'Het routingdoel wijkt af van de bevestigde Coolify-host.');
            abort_unless(filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $app->port >= 20000 && $app->port <= 40000, 422, 'Ongeldig beheerd routingdoel.');
            $intent = $cutover?->plan['routeCutover'] ?? null;
            if ($restoreSource && $intent !== null) {
                abort_unless($intent['edge'] === $this->fingerprint($settings), 409, 'De bronstack is beschikbaar. Herstel de oorspronkelijke routing-edge om ook de route terug te zetten.');
                $intent = null;
            }
            $payload = ['action' => 'apply', 'stack' => $app->id, 'sequence' => $intent['payload']['sequence'] ?? $route->sequence + 1,
                'exposure' => $route->exposure, 'domain' => $route->domain, 'host' => $server->host, 'port' => $app->port];
            if ($intent !== null) {
                abort_unless($intent['payload'] === $payload && $route->sequence === $payload['sequence'] && $intent['edge'] === $this->fingerprint($settings),
                    409, 'De vastgelegde routewissel wijkt af van de huidige route of edge. Controleer de configuratie voordat je verdergaat.');
            } else {
                DB::transaction(function () use ($route, $cutover, $payload, $settings, $restoreSource): void {
                    $route->update(['sequence' => $payload['sequence'], 'state' => 'applying']);
                    if ($cutover !== null && ! $restoreSource) {
                        $cutover->update(['state' => 'finalizing_route', 'plan' => [...$cutover->plan, 'routeCutover' => ['payload' => $payload, 'edge' => $this->fingerprint($settings)]]]);
                    }
                });
            }
            try {
                $result = app(RoutingTransport::class)->send($settings, $payload);
                abort_unless(($result['exposure'] ?? '') === $route->exposure && ($result['stack'] ?? '') === $app->id && ($result['sequence'] ?? null) === $route->sequence
                    && ($result['port'] ?? null) === $app->port && ($result['domain'] ?? '') === $route->domain && ($result['host'] ?? '') === $server->host
                    && preg_match('/^[a-f0-9]{64}$/D', $result['checksum'] ?? ''), 502, 'De routebevestiging wijkt af van de opdracht.');
                $route->update(['state' => 'configured', 'applied_host' => $server->host, 'applied_exposure' => $route->exposure, 'checksum' => $result['checksum']]);
            } catch (\Throwable $error) {
                $route->update(['state' => 'failed']);
                throw $error;
            }
        });
    }
}
