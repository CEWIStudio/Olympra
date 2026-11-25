<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Setting;
use App\Models\StackMove;
use App\Services\CentralDatabase;
use App\Services\CentralDatabaseConnection;
use App\Services\StackCatalog;
use App\Services\StackResources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StackCatalogController extends Controller
{
    public function index(StackCatalog $catalog, StackResources $resources, CentralDatabase $database): JsonResponse
    {
        $settings = $database->settings();

        return response()->json(['profiles' => $catalog->profiles(), 'maximum' => $resources->policy(),
            'central' => ['enabled' => (bool) $settings['enabled'], 'engine' => $settings['engine']]]);
    }

    public function compose(Request $request, string $id, StackCatalog $catalog): JsonResponse
    {
        $data = $request->validate(['databaseMode' => 'required|in:none,stack,central']);

        return response()->json(['filename' => 'docker-compose.yml', 'compose' => json_encode($catalog->compose($id, $data['databaseMode']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
    }

    public function resourcePolicy(Request $request, StackResources $resources): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $values = $resources->validate($request->all(), ['memoryMiB' => 65536, 'cpus' => 32, 'pids' => 4096]);
        DB::transaction(function () use ($values): void {
            $settings = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            $settings['coolify']['resourcePolicy'] = $values;
            Setting::saveCurrent($settings);
        });
        AuditEvent::record($request->user()->subject, 'stack.resource-policy.updated');

        return response()->json($values);
    }

    public function resources(Request $request, string $id, StackResources $resources, StackCatalog $catalog): JsonResponse
    {
        $app = Application::where('engine', 'coolify')->findOrFail($id);
        abort_if($app->isDirectStack(), 422);
        abort_unless($app->manageableBy($request->user()), 404);
        abort_if(Deployment::where('application_id', $id)->whereIn('state', ['queued', 'running', 'submitted'])->exists()
            || StackMove::where('application_id', $id)->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists(), 409, 'Wacht tot de stacktaak of verhuizing afgerond is.');
        $limits = $resources->validate($request->all());
        $catalog->allocations($app->provider_data['catalog'] ?? null, $app->provider_data['databaseMode'] ?? 'none', $limits);
        DB::transaction(function () use ($app, $limits): void {
            $current = Application::query()->lockForUpdate()->findOrFail($app->id);
            $current->update(['provider_data' => [...$current->provider_data, 'resources' => $limits]]);
        });
        AuditEvent::record($request->user()->subject, 'stack.resources.updated', $id);

        return response()->json(['resources' => $limits, 'redeployRequired' => true]);
    }

    public function databaseSettings(Request $request, CentralDatabase $database): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $values = $database->settings();
        $values['hasPassword'] = $values['password'] !== '';
        $values['tested'] = ($values['verified'] ?? '') === $database->fingerprint($database->settings());
        unset($values['password'], $values['verified']);

        return response()->json($values);
    }

    public function saveDatabase(Request $request, CentralDatabase $database): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['enabled' => 'required|boolean', 'engine' => 'required|in:mysql,pgsql',
            'host' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9][A-Za-z0-9.-]*[A-Za-z0-9]$/D'], 'port' => 'required|integer|min:1|max:65535',
            'username' => 'required|string|max:64', 'password' => 'nullable|string|max:1024',
            'adminDatabase' => ['required', 'regex:/^[a-zA-Z_][a-zA-Z0-9_]{0,62}$/D']]);
        $old = $database->settings();
        $data['password'] = ($data['password'] ?? '') ?: $old['password'];
        $data['port'] = (int) $data['port'];
        abort_unless($data['password'] !== '', 422, 'Vul een databasebeheerwachtwoord in.');
        $data['verified'] = $old['verified'] ?? '';
        abort_if($data['enabled'] && $data['verified'] !== $database->fingerprint($data), 422, 'Sla eerst uitgeschakeld op, test de TLS-verbinding en activeer daarna.');
        DB::transaction(function () use ($data): void {
            $settings = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            Setting::saveCurrent([...$settings, 'centralDatabase' => $data]);
        });
        AuditEvent::record($request->user()->subject, 'central-database.settings.updated');

        return response()->json(['ok' => true]);
    }

    public function testDatabase(Request $request, CentralDatabase $database): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $settings = $database->settings();
        try {
            $statement = app(CentralDatabaseConnection::class)->connect($settings)->query('SELECT 1');
            abort_unless($statement !== false && (string) $statement->fetchColumn() === '1', 502);
        } catch (\Throwable) {
            abort(502, 'Verbindingstest mislukt. Controleer adres, account, database-driver en vertrouwde CA. TLS-verificatie blijft aan.');
        }
        DB::transaction(function () use ($settings, $database): void {
            $current = Setting::query()->lockForUpdate()->findOrFail(1);
            abort_unless($database->fingerprint($current->value['centralDatabase']) === $database->fingerprint($settings), 409, 'Koppeling gewijzigd tijdens de test.');
            $current->update(['value' => [...$current->value, 'centralDatabase' => [...$settings, 'verified' => $database->fingerprint($settings)]]]);
        });

        return response()->json(['ok' => true, 'message' => 'TLS-leesverbinding bevestigd; aanmaakrechten worden pas tijdens provisioning gebruikt.']);
    }
}
