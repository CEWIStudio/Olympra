<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\StackMove;
use App\Models\StackRoute;
use App\Services\CloudflareRouting;
use App\Services\CoolifyIntegration;
use App\Services\InstallRoutingEdge;
use App\Services\RoutingTransport;
use App\Services\StackRouting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RoutingController extends Controller
{
    private const ENVIRONMENTS = ['test', 'acceptatie', 'productie'];

    private function edge(Request $request): string
    {
        return $request->validate(['edge' => ['sometimes', 'required', 'regex:/^[a-z][a-z0-9-]{0,39}$/D']])['edge'] ?? 'default';
    }

    public function settings(Request $request, StackRouting $routing, RoutingTransport $transport): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $edge = $this->edge($request);
        $values = $routing->settings($edge);
        $values['tested'] = $values['verified'] === $routing->fingerprint($values);
        unset($values['verified']);
        $inventory = ManagedServer::query()->whereNull('retiring_at')->orderBy('name')->get()
            ->filter(fn (ManagedServer $server) => ! $server->isHub() && filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
            ->map(fn (ManagedServer $server) => ['id' => $server->id, 'name' => $server->name, 'host' => $server->host, 'port' => $server->port,
                'canInstallEdge' => $server->external_vmid !== null && $server->port === 22])->values();

        return response()->json([...$values, 'publicKey' => $transport->publicKey(), 'inventory' => $inventory,
            'edges' => ['default', ...array_keys(Setting::current()['routingEdges'] ?? [])],
            'assignments' => array_combine(self::ENVIRONMENTS, array_map($routing->edgeFor(...), self::ENVIRONMENTS))]);
    }

    public function install(Request $request, StackRouting $routing, RoutingTransport $transport, InstallRoutingEdge $installer): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $edge = $this->edge($request);
        $input = $request->validate([
            'serverId' => 'required|uuid', 'hub' => 'required|ipv4', 'traefikPort' => 'required|integer|in:80,8088',
            'baseDomain' => ['required', 'max:190', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D'],
            'confirm' => 'required|accepted',
            'createDirectory' => 'sometimes|boolean',
        ]);
        Cache::lock('stack-reservation', 200)->block(2, fn () => Cache::lock('edge-routing-write', 180)->block(2, function () use ($edge, $input, $routing, $transport, $installer): void {
            $old = $routing->settings($edge);
            $refresh = ($old['proxmoxServerId'] ?? null) === $input['serverId']
                && $old['baseDomain'] === $input['baseDomain'] && $old['externalPort'] === (int) $input['traefikPort'];
            foreach (self::ENVIRONMENTS as $environment) {
                abort_if(! $refresh && $routing->edgeFor($environment) === $edge && $routing->hasRoutes($environment), 409, 'Deze koppeling heeft stackroutes. Migreer die voordat je een andere edge inricht.');
            }
            $server = ManagedServer::findOrFail($input['serverId']);
            $values = $installer->install($server, $input, $transport, $refresh ? $old : null);
            $this->persist([...$values, 'verified' => $routing->fingerprint($values)], $edge);
        }));
        AuditEvent::record($request->user()->subject, 'routing.edge.installed', $input['serverId']);

        return response()->json(['ok' => true]);
    }

    public function assignments(Request $request, StackRouting $routing): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $values = $request->validate(array_fill_keys(self::ENVIRONMENTS, ['required', 'regex:/^[a-z][a-z0-9-]{0,39}$/D']));
        Cache::lock('stack-reservation', 20)->block(2, fn () => Cache::lock('edge-routing-write', 30)->block(2, function () use ($values, $routing): void {
            $edges = Setting::current()['routingEdges'] ?? [];
            foreach ($values as $environment => $edge) {
                abort_unless($edge === 'default' || isset($edges[$edge]), 422, 'Kies een opgeslagen Traefik-koppeling.');
                abort_if($edge !== $routing->edgeFor($environment) && $routing->hasRoutes($environment), 409,
                    'Er zijn routes in deze omgeving. Verplaats die via een afzonderlijke routemigratie.');
            }
            DB::transaction(function () use ($values): void {
                $settings = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
                Setting::saveCurrent([...$settings, 'routingAssignments' => $values]);
            });
        }));
        AuditEvent::record($request->user()->subject, 'routing.assignments.updated');

        return response()->json(['ok' => true]);
    }

    public function key(Request $request, RoutingTransport $transport): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);

        return Cache::lock('routing-key', 30)->block(2, fn () => response()->json(['publicKey' => $transport->createKey()]));
    }

    public function save(Request $request, StackRouting $routing): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $edge = $this->edge($request);
        $values = $request->validate(['enabled' => 'required|boolean', 'host' => 'required|ipv4', 'port' => 'required|integer|min:1|max:65535',
            'publishOnProductionMove' => 'sometimes|boolean', 'allowExternal' => 'required|boolean', 'internalPort' => 'required|integer|min:1|max:65535|not_in:8088', 'internalScheme' => 'required|in:http,https',
            'internalEntryPoint' => ['required', 'different:entryPoint', 'regex:/^[a-zA-Z][a-zA-Z0-9_-]{0,39}$/D'],
            'hostKey' => ['required', 'string', 'regex:/^ssh-ed25519 [A-Za-z0-9+\/]{40,200}={0,3}$/D'],
            'entryPoint' => ['required', 'regex:/^[a-zA-Z][a-zA-Z0-9_-]{0,39}$/D'],
            'baseDomain' => ['required', 'max:190', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D']]);
        $values['port'] = (int) $values['port'];
        $values['internalPort'] = (int) $values['internalPort'];
        Cache::lock('stack-reservation', 20)->block(2, fn () => Cache::lock('edge-routing-write', 180)->block(2, function () use ($values, $routing, $edge): void {
            $old = $routing->settings($edge);
            $values['publishOnProductionMove'] ??= $old['publishOnProductionMove'] ?? false;
            abort_if($values['publishOnProductionMove'] && (! empty($old['externalOnly']) || $values['internalScheme'] !== 'https' || $values['internalPort'] !== 443), 422, 'Gebruik voor Test interne HTTPS op poort 443.');
            if (! empty($old['externalOnly'])) {
                $values['externalOnly'] = true;
                $values['externalPort'] = $old['externalPort'];
                $values['proxmoxServerId'] = $old['proxmoxServerId'];
                $values += array_intersect_key($old, array_flip(['composeOverride', 'composeOverrideAutoLoad']));
                abort_if($routing->fingerprint($values) !== $routing->fingerprint($old), 422, 'Pas de automatische koppeling aan via Traefik via Proxmox koppelen.');
                abort_if($values['enabled'] && ! $values['allowExternal'], 422, 'Deze automatisch ingerichte koppeling heeft alleen een Cloudflare-ingang.');
            }
            $same = $routing->fingerprint($values) === $routing->fingerprint($old);
            if (! $same) {
                foreach (self::ENVIRONMENTS as $environment) {
                    abort_if($routing->edgeFor($environment) === $edge && $routing->hasRoutes($environment), 409,
                        'Er zijn domeinen op deze koppeling vastgelegd. Verplaats die via een afzonderlijk migratieplan.');
                }
            }
            $values = [...$values, 'verified' => $same ? $old['verified'] : '', 'cloudflareReady' => $same && $old['cloudflareReady'],
                'cloudflare' => $same ? ($old['cloudflare'] ?? null) : null];
            abort_if($values['enabled'] && (($values['allowExternal'] && ! $values['cloudflareReady']) || $values['verified'] !== $routing->fingerprint($values)), 422, 'Sla uitgeschakeld op, test SSH en verifieer voor externe toegang ook de Cloudflare-route voordat je activeert.');
            $this->persist($values, $edge);
        }));
        AuditEvent::record($request->user()->subject, 'routing.settings.updated');

        return response()->json(['ok' => true]);
    }

    private function persist(array $values, string $edge): void
    {
        DB::transaction(function () use ($values, $edge): void {
            $settings = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            if ($edge === 'default') {
                $settings['routing'] = $values;
            } else {
                $settings['routingEdges'][$edge] = $values;
            }
            Setting::saveCurrent($settings);
        });
    }

    public function test(Request $request, StackRouting $routing, RoutingTransport $transport): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $edge = $this->edge($request);
        Cache::lock('edge-routing-write', 180)->block(2, function () use ($routing, $transport, $edge): void {
            $values = $routing->settings($edge);
            $result = $transport->send($values, ['action' => 'ping']);
            abort_unless(($result['protocol'] ?? null) === 1 && ($result['baseDomain'] ?? '') === $values['baseDomain']
                && ($result['entryPoint'] ?? '') === $values['entryPoint'] && ($result['internalEntryPoint'] ?? '') === $values['internalEntryPoint'], 409, 'De edge-helper gebruikt een andere domeinbasis of entrypoint.');
            $this->persist([...$values, 'verified' => $routing->fingerprint($values)], $edge);
        });

        return response()->json(['ok' => true, 'message' => 'Beperkte SSH-helper bevestigd; dit test nog niet of Traefik de map leest of de website bereikbaar is.']);
    }

    public function cloudflare(Request $request, StackRouting $routing, CloudflareRouting $cloudflare): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $edge = $this->edge($request);
        $input = $request->validate(['confirm' => 'required|accepted', 'existingOnly' => 'sometimes|boolean']);
        $existingOnly = (bool) ($input['existingOnly'] ?? false);
        $required = $existingOnly ? 'nullable' : 'required';
        $input += $request->validate(['token' => [$required, 'string', 'max:512'],
            'accountId' => [$required, 'regex:/^[a-f0-9]{32}$/D'], 'zoneId' => [$required, 'regex:/^[a-f0-9]{32}$/D'], 'tunnelId' => [$required, 'uuid'],
            'hostname' => ['nullable', 'max:253', 'regex:/^[a-z0-9.-]+$/D'],
            'service' => ['required', 'regex:/^http:\/\/[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}:(?:80|8088)$/D']]);
        abort_if(empty($input['hostname']) && $existingOnly, 422, 'Vul de bestaande Cloudflare-hostnaam in.');
        abort_if(empty($input['hostname']) && ! str_ends_with($input['service'], ':8088'), 422, 'Gebruik voor een wildcard de aparte Traefik-ingang op poort 8088.');
        $result = Cache::lock('edge-routing-write', 180)->block(2, function () use ($input, $existingOnly, $routing, $cloudflare, $edge): array {
            $values = $routing->settings($edge);
            abort_unless($values['verified'] === $routing->fingerprint($values), 422, 'Test eerst de opgeslagen edge-koppeling.');
            abort_if(! empty($values['externalOnly']) && parse_url($input['service'], PHP_URL_PORT) !== $values['externalPort'],
                422, 'Gebruik de tunnelpoort die bij de automatische Traefik-koppeling is gevonden.');
            abort_if($values['cloudflareReady'] && ($values['cloudflare']['hostname'] ?? null) !== ($input['hostname'] ?? null),
                409, 'Gebruik een aparte Traefik-koppeling om het eerder bevestigde Cloudflare-bereik te behouden.');
            if ($existingOnly) {
                abort_unless(preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.'.preg_quote($values['baseDomain'], '/').'$/D', $input['hostname']),
                    422, 'Kies één bestaande hostnaam onder de ingestelde domeinbasis.');
                $result = ['hostname' => $input['hostname'], 'service' => $input['service'], 'operatorConfirmed' => true];
            } else {
                $result = empty($input['hostname']) ? $cloudflare->prepare($input, $values) : $cloudflare->verifyHostname($input, $values);
            }
            $this->persist([...$values, 'cloudflareReady' => true, 'cloudflare' => $result], $edge);

            return $result;
        });
        AuditEvent::record($request->user()->subject, $existingOnly ? 'routing.cloudflare.hostname.confirmed' : 'routing.cloudflare.prepared');

        return response()->json(['ok' => true, ...$result]);
    }

    public function apply(Request $request, string $id, StackRouting $routing): JsonResponse
    {
        $app = Application::where('engine', 'coolify')->findOrFail($id);
        abort_unless($app->manageableBy($request->user()), 404);
        $this->authorizeDirectRouting($request, $app, $routing);
        abort_if(Deployment::where('application_id', $id)->whereIn('state', ['queued', 'running', 'submitted'])->exists()
            || StackMove::where('application_id', $id)->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists(), 409, 'Wacht tot de deployment of verhuizing afgerond is.');
        abort_unless(StackRoute::find($id), 422, 'Leg eerst een domein vast.');
        $remote = app(CoolifyIntegration::class)->remote($app);
        abort_unless(str_starts_with($remote['status'] ?? '', 'running') && ! str_contains($remote['status'], 'unhealthy'), 422, 'De stack is nog niet als draaiend bevestigd.');
        $routing->apply($app);
        AuditEvent::record($request->user()->subject, 'stack.domain.applied', $id);

        return response()->json($routing->shape($app));
    }

    public function assign(Request $request, string $id, StackRouting $routing): JsonResponse
    {
        $app = Application::where('engine', 'coolify')->findOrFail($id);
        abort_unless($app->manageableBy($request->user()), 404);
        $this->authorizeDirectRouting($request, $app, $routing);
        $data = $request->validate(['domain' => 'required|string|max:253', 'exposure' => 'required|in:internal,external', 'publish' => 'sometimes|boolean']);
        abort_if(Deployment::where('application_id', $id)->whereIn('state', ['queued', 'running', 'submitted'])->exists()
            || StackMove::where('application_id', $id)->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists(), 409, 'Wacht tot de deployment of verhuizing afgerond is.');
        abort_if($data['exposure'] === 'external' && ! ($data['publish'] ?? false), 422, 'Bevestig externe publicatie.');
        $route = Cache::lock('stack-reservation', 10)->block(2, fn () => $routing->reserve($app, $data['domain'], $data['exposure']));
        if ($route->sequence > 0) {
            $routing->apply($app);
        }
        AuditEvent::record($request->user()->subject, 'stack.domain.assigned', $id);

        return response()->json($routing->shape($app));
    }

    private function authorizeDirectRouting(Request $request, Application $app, StackRouting $routing): void
    {
        if ($app->isDirectStack()) {
            abort_unless($request->user()->isSuperUser(), 403);
            abort_unless($routing->supportsDirectStack($app), 422, 'Gebruik voor domeinroutering één HTTP-hostpoort tussen 20000 en 40000.');
        }
    }
}
