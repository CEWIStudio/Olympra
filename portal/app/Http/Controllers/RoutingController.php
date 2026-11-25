<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Setting;
use App\Models\StackMove;
use App\Models\StackRoute;
use App\Services\CloudflareRouting;
use App\Services\CoolifyIntegration;
use App\Services\RoutingTransport;
use App\Services\StackRouting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RoutingController extends Controller
{
    public function settings(Request $request, StackRouting $routing, RoutingTransport $transport): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $values = $routing->settings();
        $values['tested'] = $values['verified'] === $routing->fingerprint($values);
        unset($values['verified']);

        return response()->json([...$values, 'publicKey' => $transport->publicKey()]);
    }

    public function key(Request $request, RoutingTransport $transport): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);

        return Cache::lock('routing-key', 30)->block(2, fn () => response()->json(['publicKey' => $transport->createKey()]));
    }

    public function save(Request $request, StackRouting $routing): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $values = $request->validate(['enabled' => 'required|boolean', 'host' => 'required|ipv4', 'port' => 'required|integer|min:1|max:65535',
            'allowExternal' => 'required|boolean', 'internalPort' => 'required|integer|min:1|max:65535|not_in:8088', 'internalScheme' => 'required|in:http,https',
            'internalEntryPoint' => ['required', 'different:entryPoint', 'regex:/^[a-zA-Z][a-zA-Z0-9_-]{0,39}$/D'],
            'hostKey' => ['required', 'string', 'regex:/^ssh-ed25519 [A-Za-z0-9+\/]{40,200}={0,3}$/D'],
            'entryPoint' => ['required', 'regex:/^[a-zA-Z][a-zA-Z0-9_-]{0,39}$/D'],
            'baseDomain' => ['required', 'max:190', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D']]);
        $values['port'] = (int) $values['port'];
        $values['internalPort'] = (int) $values['internalPort'];
        Cache::lock('edge-routing-write', 180)->block(2, function () use ($values, $routing): void {
            $old = $routing->settings();
            $same = $routing->fingerprint($values) === $routing->fingerprint($old);
            abort_if(! $same && StackRoute::exists(), 409, 'Er zijn domeinen vastgelegd. Verplaats de centrale edge-koppeling niet zonder afzonderlijk migratieplan.');
            $values = [...$values, 'verified' => $same ? $old['verified'] : '', 'cloudflareReady' => $same && $old['cloudflareReady'],
                'cloudflare' => $same ? ($old['cloudflare'] ?? null) : null];
            abort_if($values['enabled'] && (($values['allowExternal'] && ! $values['cloudflareReady']) || $values['verified'] !== $routing->fingerprint($values)), 422, 'Sla uitgeschakeld op, test SSH en configureer voor externe toegang ook de Cloudflare-wildcard voordat je activeert.');
            $this->persist($values);
        });
        AuditEvent::record($request->user()->subject, 'routing.settings.updated');

        return response()->json(['ok' => true]);
    }

    private function persist(array $values): void
    {
        DB::transaction(function () use ($values): void {
            $settings = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            Setting::saveCurrent([...$settings, 'routing' => $values]);
        });
    }

    public function test(Request $request, StackRouting $routing, RoutingTransport $transport): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        Cache::lock('edge-routing-write', 180)->block(2, function () use ($routing, $transport): void {
            $values = $routing->settings();
            $result = $transport->send($values, ['action' => 'ping']);
            abort_unless(($result['protocol'] ?? null) === 1 && ($result['baseDomain'] ?? '') === $values['baseDomain']
                && ($result['entryPoint'] ?? '') === $values['entryPoint'] && ($result['internalEntryPoint'] ?? '') === $values['internalEntryPoint'], 409, 'De edge-helper gebruikt een andere domeinbasis of entrypoint.');
            $this->persist([...$values, 'verified' => $routing->fingerprint($values)]);
        });

        return response()->json(['ok' => true, 'message' => 'Beperkte SSH-helper bevestigd; dit test nog niet of Traefik de map leest of de website bereikbaar is.']);
    }

    public function cloudflare(Request $request, StackRouting $routing, CloudflareRouting $cloudflare): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $input = $request->validate(['confirm' => 'required|accepted', 'token' => 'required|string|max:512',
            'accountId' => ['required', 'regex:/^[a-f0-9]{32}$/D'], 'zoneId' => ['required', 'regex:/^[a-f0-9]{32}$/D'], 'tunnelId' => 'required|uuid',
            'service' => ['required', 'regex:/^http:\/\/[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}:8088$/D']]);
        $result = Cache::lock('edge-routing-write', 180)->block(2, function () use ($input, $routing, $cloudflare): array {
            $values = $routing->settings();
            abort_unless($values['verified'] === $routing->fingerprint($values), 422, 'Test eerst de opgeslagen edge-koppeling.');
            $result = $cloudflare->prepare($input, $values);
            $this->persist([...$values, 'cloudflareReady' => true, 'cloudflare' => $result]);

            return $result;
        });
        AuditEvent::record($request->user()->subject, 'routing.cloudflare.prepared');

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
