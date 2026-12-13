<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\StackMove;
use App\Models\StackRoute;
use App\Models\User;
use App\Services\CoolifyClient;
use App\Services\CoolifyIntegration;
use App\Services\RoutingTransport;
use App\Services\StackMover;
use App\Services\StackRouting;
use App\Services\StackVolumes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StackRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::saveCurrent([...Setting::current(), 'coolify' => ['enabled' => true, 'token' => 'provider-fixture', 'installation' => str_repeat('a', 64)]]);
        $this->configure();
    }

    private function actor(string $role = 'viewer'): User
    {
        return User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'groups' => [], 'managed_locally' => true, 'local_login_enabled' => true, 'is_active' => true]);
    }

    private function configure(): array
    {
        $settings = ['enabled' => true, 'host' => '192.168.40.10', 'port' => 22, 'hostKey' => 'ssh-ed25519 '.str_repeat('A', 64),
            'baseDomain' => 'apps.example.test', 'entryPoint' => 'web', 'internalEntryPoint' => 'internal', 'internalPort' => 8089, 'internalScheme' => 'http', 'allowExternal' => true, 'cloudflareReady' => true];
        $settings['verified'] = app(StackRouting::class)->fingerprint($settings);
        Setting::saveCurrent([...Setting::current(), 'routing' => $settings]);

        return $settings;
    }

    private function stack(User $owner, string $host = '192.168.40.23'): Application
    {
        $server = ManagedServer::create(['name' => 'host', 'host' => $host, 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [],
            'coolify' => ['state' => 'ready', 'host' => $host, 'uuid' => 'host-'.str_replace('.', '-', $host)]]);

        return Application::create(['server_id' => $server->id, 'user_id' => $owner->id, 'slug' => 'portal', 'project' => 42,
            'engine' => 'coolify', 'provider_uuid' => 'app-'.Str::uuid(), 'port' => 20080, 'container_port' => 8080,
            'provider_data' => ['origin' => app(CoolifyClient::class)->origin(), 'branch' => 'main', 'buildPack' => 'dockercompose', 'path' => '/docker-compose.yml']]);
    }

    public function test_monitor_path_is_scoped_to_stack_managers_and_stays_on_the_stack_domain(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $endpoint = '/api/stacks/'.$app->id.'/monitor-path';
        $this->assertSame('/', $app->fresh()->monitor_path);
        $this->actingAs($this->actor())->putJson($endpoint, ['path' => '/healthz'])->assertNotFound();
        foreach (['//other', 'https://other', '/health/../other', '/%2f', '/?token=abc', '/'.str_repeat('a', 200)] as $path) {
            $this->actingAs($owner)->putJson($endpoint, ['path' => $path])->assertUnprocessable();
        }
        foreach (['/healthz', '/healthz/readiness', '/'] as $path) {
            $this->actingAs($owner)->putJson($endpoint, ['path' => $path])->assertOk()->assertJsonPath('monitorPath', $path);
            $this->assertSame($path, $app->fresh()->monitor_path);
        }
    }

    private function ack(array $payload): array
    {
        return ['ok' => true, ...$payload, 'checksum' => str_repeat('c', 64)];
    }

    public function test_an_edge_can_be_shared_and_a_move_updates_its_backend_address(): void
    {
        $routing = app(StackRouting::class);
        $edge = [...$routing->settings(), 'host' => '192.168.40.11', 'baseDomain' => 'shared.example.test'];
        $edge['verified'] = $routing->fingerprint($edge);
        Setting::saveCurrent([...Setting::current(), 'routingEdges' => ['shared' => $edge]]);
        $admin = $this->actor('admin');
        $this->actingAs($admin)->putJson('/api/routing/assignments', ['test' => 'shared', 'acceptatie' => 'default', 'productie' => 'shared'])->assertOk();
        $stack = $this->stack($admin);
        $target = ManagedServer::create(['name' => 'Productie', 'host' => '192.168.40.24', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [],
            'coolify' => ['environment' => 'productie', 'state' => 'ready', 'host' => '192.168.40.24']]);
        $route = $routing->reserve($stack, 'portal.shared.example.test');
        $this->mock(RoutingTransport::class)->shouldReceive('send')->once()
            ->withArgs(fn ($profile, $payload) => $profile['host'] === $edge['host'] && $payload['host'] === $target->host
                && $payload['domain'] === $route->domain)
            ->andReturnUsing(fn ($profile, $payload) => $this->ack($payload));
        $routing->apply($stack, $target);
        $this->assertSame($target->host, $route->fresh()->applied_host);
        $this->putJson('/api/routing/assignments', ['test' => 'default', 'acceptatie' => 'default', 'productie' => 'shared'])->assertConflict();
    }

    public function test_domain_rights_are_scoped_to_the_stack_and_do_not_grant_host_access(): void
    {
        $owner = $this->actor();
        $foreign = $this->actor();
        $app = $this->stack($owner);
        $other = $this->stack($foreign);
        $this->actingAs($owner)->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => 'portal.apps.example.test', 'exposure' => 'external', 'publish' => false])->assertUnprocessable();
        $this->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => 'portal.apps.example.test', 'exposure' => 'external', 'publish' => true])->assertOk()->assertJsonPath('state', 'pending');
        $this->putJson('/api/stacks/'.$other->id.'/domain', ['domain' => 'other.apps.example.test', 'exposure' => 'external', 'publish' => true])->assertNotFound();
        $this->postJson('/api/stacks/'.$other->id.'/domain/apply')->assertNotFound();
        $this->getJson('/api/routing/settings')->assertForbidden();
        $this->postJson('/api/routing/cloudflare', [])->assertForbidden();
        $this->assertFalse(ManagedServer::find($app->server_id)->visibleTo($owner));
        $this->actingAs($foreign)->putJson('/api/stacks/'.$other->id.'/domain', ['domain' => 'portal.apps.example.test', 'exposure' => 'external', 'publish' => true])->assertConflict();
        $this->actingAs($owner)->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => 'changed.apps.example.test', 'exposure' => 'external', 'publish' => true])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_only_superusers_see_local_firewall_addresses_on_the_stack_page(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $app->update(['provider_uuid' => null]);
        app(StackRouting::class)->reserve($app, 'portal.apps.example.test');
        $path = '/api/stacks/'.$app->id;
        $this->actingAs($owner)->getJson($path)->assertOk()->assertJsonMissingPath('routing.firewall');
        $this->actingAs($this->actor('admin'))->getJson($path)->assertOk()
            ->assertJsonPath('routing.firewall.source', '192.168.40.10')
            ->assertJsonPath('routing.firewall.destination', '192.168.40.23')
            ->assertJsonPath('routing.firewall.port', 20080);
    }

    public function test_foreign_names_and_disabled_routing_cannot_be_reserved(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $this->actingAs($owner);
        foreach (['evil.test', 'a.b.apps.example.test', 'portal.apps.example.test`) || Host(`admin.test', '*.apps.example.test', 'https://portal.apps.example.test'] as $domain) {
            $this->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => $domain, 'exposure' => 'external', 'publish' => true])->assertUnprocessable();
        }
        $settings = app(StackRouting::class)->settings();
        Setting::saveCurrent([...Setting::current(), 'routing' => [...$settings, 'enabled' => false]]);
        $this->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => 'portal.apps.example.test', 'exposure' => 'external', 'publish' => true])->assertUnprocessable();
        $this->assertSame(0, StackRoute::count());
    }

    public function test_admin_can_install_a_verified_traefik_edge_through_proxmox(): void
    {
        $admin = $this->actor('admin');
        $this->stack($admin);
        $url = 'https://pve.example.test:8006';
        $uuid = 'b02fe0be-d561-4a14-9ed8-97dad891bc22';
        $hostKey = 'ssh-ed25519 '.str_repeat('A', 68);
        Setting::saveCurrent([...Setting::current(), 'proxmox' => ['url' => $url, 'tokenId' => 'fixture', 'tokenSecret' => 'fixture']]);
        $edge = ManagedServer::create(['name' => 'Traefik', 'host' => '192.168.45.12', 'port' => 22, 'ssh_user' => 'provisioner',
            'groups' => [], 'subjects' => [], 'external_vmid' => 101, 'external_cluster' => hash('sha256', $url),
            'external_identity' => hash('sha256', $uuid)]);
        $commands = [];
        Http::fake([
            '*/cluster/resources' => Http::response(['data' => [['type' => 'qemu', 'vmid' => 101, 'node' => 'pve', 'status' => 'running']]]),
            '*/qemu/101/config' => Http::response(['data' => ['smbios1' => 'uuid='.$uuid]]),
            '*/agent/network-get-interfaces' => Http::response(['data' => ['result' => [['ip-addresses' => [['ip-address' => $edge->host]]]]]]),
            '*/agent/file-read?*' => Http::response(['data' => ['content' => $hostKey.' root@traefik']]),
            '*/agent/exec' => function ($request) use (&$commands) {
                $commands[] = $request->data();

                return Http::response(['data' => ['pid' => 7]]);
            },
            '*/agent/exec-status?*' => Http::response(['data' => ['exited' => true, 'exitcode' => 0,
                'out-data' => json_encode(['entryPoint' => 'web', 'internalEntryPoint' => 'olympra-internal',
                    'composeOverride' => '/opt/edge/compose.override.yaml', 'composeOverrideAutoLoad' => true])]]),
        ]);
        $transport = $this->mock(RoutingTransport::class);
        $transport->shouldReceive('createKey')->twice()->andReturn($hostKey);
        $transport->shouldReceive('send')->twice()
            ->withArgs(fn (array $settings, array $payload) => $settings['hostKey'] === $hostKey && $payload === ['action' => 'ping'])
            ->andReturn(['protocol' => 1, 'entryPoint' => 'web', 'internalEntryPoint' => 'olympra-internal', 'baseDomain' => 'example.test']);
        $input = ['serverId' => $edge->id, 'hub' => '192.168.40.10', 'traefikPort' => 80, 'baseDomain' => 'example.test', 'confirm' => true, 'createDirectory' => true];
        $this->actingAs($this->actor())->postJson('/api/routing/install', $input)->assertForbidden();
        $this->actingAs($admin)->postJson('/api/routing/install', [...$input, 'confirm' => false])->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson('/api/routing/install', $input)->assertOk();
        $this->assertSame(['/usr/bin/timeout', '100', '/usr/bin/python3', '-'], $commands[0]['command']);
        $this->assertLessThan(65536, strlen($commands[0]['input-data']));
        $routing = app(StackRouting::class);
        $saved = $routing->settings();
        $this->assertSame($hostKey, $saved['hostKey']);
        $this->assertSame(80, $saved['externalPort']);
        $this->assertTrue($saved['externalOnly']);
        $this->assertSame('/opt/edge/compose.override.yaml', $saved['composeOverride']);
        $this->assertTrue($saved['composeOverrideAutoLoad']);
        $this->assertFalse($saved['enabled']);
        $this->assertFalse($saved['cloudflareReady']);
        $this->assertSame($routing->fingerprint($saved), $saved['verified']);
        Setting::saveCurrent([...Setting::current(), 'routing' => [...$saved, 'enabled' => true, 'cloudflareReady' => true]]);
        $this->postJson('/api/routing/install', $input)->assertOk();
        $this->assertCount(2, $commands);
        $this->assertTrue($routing->settings()['enabled']);
        $this->assertTrue($routing->settings()['cloudflareReady']);
    }

    public function test_admin_removes_stack_after_traefik_withdrawal_and_preserves_volumes(): void
    {
        $admin = $this->actor('admin');
        $app = $this->stack($admin);
        $route = app(StackRouting::class)->reserve($app, 'portal.apps.example.test');
        $route->update(['sequence' => 1, 'state' => 'configured', 'applied_host' => '192.168.40.23']);
        $client = $this->mock(CoolifyIntegration::class);
        $client->shouldReceive('remote')->once()->withArgs(fn ($stack, $allowMissing) => $stack->id === $app->id && ! $allowMissing)->andReturn(['status' => 'running']);
        $client->shouldReceive('remote')->once()->withArgs(fn ($stack, $allowMissing) => $stack->id === $app->id && $allowMissing)->andReturnNull();
        $this->mock(StackVolumes::class)->shouldReceive('observedImages')->once()
            ->withArgs(fn ($server, $uuid) => $server->id === $app->server_id && $uuid === $app->provider_uuid)->andReturn([]);
        $this->mock(RoutingTransport::class)->shouldReceive('send')->once()->andReturnUsing(function ($settings, $payload): array {
            $this->assertSame('withdraw', $payload['action']);
            $this->assertSame(2, $payload['sequence']);

            return ['stack' => $payload['stack'], 'sequence' => 2, 'checksum' => hash('sha256', "{\"http\":{}}\n")];
        });
        Http::fake(function ($request) use ($app) {
            $this->assertSame('DELETE', $request->method());
            $this->assertStringContainsString('delete_volumes=false', $request->url());
            $this->assertStringContainsString('delete_backups=false', $request->url());
            $this->assertSame('withdrawn', StackRoute::findOrFail($app->id)->state);

            return Http::response(['message' => 'Application deleted.']);
        });
        $this->actingAs($this->actor())->deleteJson('/api/stacks/'.$app->id, ['confirm' => true])->assertForbidden();
        $this->actingAs($admin)->deleteJson('/api/stacks/'.$app->id, ['confirm' => false])->assertUnprocessable();
        $this->deleteJson('/api/stacks/'.$app->id, ['confirm' => true])->assertOk();
        $this->assertSoftDeleted($app);
        $this->assertNull(Application::withTrashed()->findOrFail($app->id)->port);
        $this->assertNull(StackRoute::find($app->id));
    }

    public function test_delete_checks_the_host_before_retiring_a_stack_that_coolify_no_longer_lists(): void
    {
        $admin = $this->actor('admin');
        $app = $this->stack($admin);
        $app->update(['provider_data' => [...$app->provider_data, 'deleting' => true, 'deleteRequestedAt' => now()->toIso8601String()]]);
        $this->mock(CoolifyIntegration::class)->shouldReceive('remote')->times(3)->withArgs(
            fn ($stack, $allowMissing) => $stack->id === $app->id && $allowMissing)->andReturnNull();
        $this->mock(StackVolumes::class)->shouldReceive('observedImages')->times(3)
            ->andReturn(null, [['service' => 'app']], []);
        Http::fake();
        $url = '/api/stacks/'.$app->id;

        $this->actingAs($admin)->deleteJson($url, ['confirm' => true])->assertConflict();
        $this->deleteJson($url, ['confirm' => true])->assertAccepted()->assertJsonPath('state', 'pending');
        $this->assertNotSoftDeleted($app);
        $this->assertSame(20080, $app->fresh()->port);
        $this->deleteJson($url, ['confirm' => true])->assertOk()->assertJsonPath('state', 'deleted');
        $this->assertSoftDeleted($app);
        Http::assertNothingSent();
    }

    public function test_delete_returns_pending_while_coolify_processes_the_request(): void
    {
        $admin = $this->actor('admin');
        $app = $this->stack($admin);
        $client = $this->mock(CoolifyIntegration::class);
        $client->shouldReceive('remote')->times(4)->andReturn(['status' => 'running'], ['status' => 'running'], ['status' => 'running'], null);
        $this->mock(StackVolumes::class)->shouldReceive('observedImages')->once()->andReturn([]);
        Http::fake(['*/applications/*' => Http::response(['message' => 'Application deletion request queued.'])]);

        $url = '/api/stacks/'.$app->id;
        $this->actingAs($admin)->deleteJson($url, ['confirm' => true])->assertAccepted()->assertJsonPath('state', 'pending');
        $this->deleteJson($url, ['confirm' => true])->assertAccepted()->assertJsonPath('state', 'pending');
        $this->assertNotSoftDeleted($app);
        $this->deleteJson($url, ['confirm' => true])->assertOk()->assertJsonPath('state', 'deleted');
        Http::assertSentCount(1);
    }

    public function test_edge_settings_require_confirmation_and_cannot_change_when_domains_exist(): void
    {
        $values = $this->configure();
        $admin = $this->actor('admin');
        $this->actingAs($admin)->postJson('/api/routing/settings', [...$values, 'host' => '192.168.40.11'])->assertUnprocessable();
        $app = $this->stack($admin);
        app(StackRouting::class)->reserve($app, 'portal.apps.example.test');
        $this->postJson('/api/routing/settings', [...$values, 'enabled' => false])->assertOk();
        $this->postJson('/api/routing/settings', [...$values, 'enabled' => false, 'host' => '192.168.40.11'])->assertConflict();
        $this->assertArrayNotHasKey('routing', $this->getJson('/api/settings')->assertOk()->json());
    }

    public function test_successful_deployment_applies_the_route_and_never_marks_a_failed_route_as_configured(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        app(StackRouting::class)->reserve($app, 'portal.apps.example.test');
        $transport = $this->mock(RoutingTransport::class);
        $transport->shouldReceive('send')->once()->andReturnUsing(fn ($settings, $payload) => $this->ack($payload));
        $sha = str_repeat('a', 40);
        $server = ManagedServer::findOrFail($app->server_id);
        $server->update(['coolify' => [...$server->coolify, 'origin' => app(CoolifyClient::class)->origin()]]);
        $this->mock(StackVolumes::class)->shouldReceive('observedImages')->once()->andReturn([]);
        Http::fake([
            '*/deployments/deploy-fixture' => Http::response(['application_id' => 1, 'deployment_uuid' => 'deploy-fixture', 'status' => 'finished', 'commit' => $sha]),
            '*/servers/'.$server->coolify['uuid'] => Http::response(['ip' => $server->host, 'user' => 'olympra-coolify',
                'settings' => ['is_reachable' => true, 'is_usable' => true]]),
            '*/deployments/applications/'.$app->provider_uuid => Http::response(['deployments' => [
                ['deployment_uuid' => 'deploy-fixture', 'commit' => $sha, 'status' => 'finished'],
            ]]),
            '*/applications/'.$app->provider_uuid => Http::response(['description' => 'Olympra managed '.$app->id,
                'destination' => ['server' => ['uuid' => $server->coolify['uuid']]]]),
        ]);
        $job = Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id, 'action' => 'deploy', 'state' => 'submitted',
            'sha' => $sha, 'result' => ['origin' => app(CoolifyClient::class)->origin(), 'deployment' => 'deploy-fixture']]);
        $this->assertSame(1, app(CoolifyIntegration::class)->poll());
        $this->assertSame('succeeded', $job->fresh()->state);
        $route = StackRoute::findOrFail($app->id);
        $this->assertSame('configured', $route->state);
        $this->assertSame('192.168.40.23', $route->applied_host);
        $transport->shouldReceive('send')->once()->andThrow(new \RuntimeException('fixture unreachable'));
        try {
            app(StackRouting::class)->apply($app);
            $this->fail('Expected connection failure');
        } catch (\RuntimeException $error) {
            $this->assertSame('fixture unreachable', $error->getMessage());
        }
        $this->assertSame('failed', $route->fresh()->state);
        $this->assertSame(2, $route->fresh()->sequence);
    }

    public function test_test_domain_is_private_until_production_cutover_and_private_again_on_recovery(): void
    {
        $routing = app(StackRouting::class);
        $edge = [...$routing->settings(), 'internalScheme' => 'https', 'internalPort' => 443, 'publishOnProductionMove' => true];
        $edge['verified'] = $routing->fingerprint($edge);
        Setting::saveCurrent([...Setting::current(), 'routing' => $edge]);
        $admin = $this->actor('admin');
        $app = $this->stack($admin);
        $source = ManagedServer::findOrFail($app->server_id);
        $target = ManagedServer::findOrFail($this->stack($admin, '192.168.40.24')->server_id);
        $target->update(['coolify' => [...$target->coolify, 'environment' => 'productie']]);
        $domain = 'portal.apps.example.test';
        $this->actingAs($admin)->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => $domain, 'exposure' => 'external', 'publish' => true])->assertUnprocessable();
        $route = $routing->reserve($app, $domain);
        $this->assertSame('https://portal.apps.example.test', $routing->shape($app)['url']);
        $routing->assertMoveEdge($app, $target);
        $this->assertSame('internal', $route->fresh()->exposure);
        $move = StackMove::create(['application_id' => $app->id, 'source_id' => $source->id, 'target_id' => $target->id, 'target_port' => $app->port,
            'user_id' => $admin->id, 'state' => 'awaiting_verification', 'plan' => ['routeExposure' => 'external', 'routeDomain' => $domain]]);
        $this->postJson('/api/stack-moves/'.$move->id.'/finish', ['confirm' => true, 'applicationChecked' => true])->assertUnprocessable();
        $this->mock(RoutingTransport::class)->shouldReceive('send')->twice()
            ->andReturnUsing(fn ($settings, $payload) => $this->ack($payload));
        $routing->apply($app, $target, $move);
        $this->assertSame('external', $route->fresh()->applied_exposure);
        $this->assertSame($target->host, $route->fresh()->applied_host);
        $routing->apply($app, $source, $move->fresh(), restoreSource: true);
        $this->assertSame('internal', $route->fresh()->applied_exposure);
        $this->assertSame($source->host, $route->fresh()->applied_host);
        $this->assertSame($domain, $route->fresh()->domain);
    }

    public function test_interrupted_route_cutover_can_be_resumed_without_allocating_a_new_sequence(): void
    {
        $admin = $this->actor('admin');
        $app = $this->stack($admin);
        $targetApp = $this->stack($admin, '192.168.40.24');
        $targetApp->forceDelete();
        app(StackRouting::class)->reserve($app, 'portal.apps.example.test');
        $move = StackMove::create(['application_id' => $app->id, 'source_id' => $app->server_id, 'target_id' => $targetApp->server_id, 'target_port' => $app->port,
            'user_id' => $admin->id, 'state' => 'awaiting_verification', 'plan' => ['origin' => app(CoolifyClient::class)->origin(), 'deployment' => 'move-deploy',
                'sourceHost' => '192.168.40.23', 'targetHost' => '192.168.40.24', 'sourceUuid' => $app->provider_uuid, 'targetUuid' => 'new-app', 'targetDestination' => 'new-destination', 'sha' => str_repeat('d', 40), 'automatic' => false]]);
        $targetStatus = 'running:healthy';
        Http::fake(['*/deployments/move-deploy' => Http::response(['deployment_uuid' => 'move-deploy', 'status' => 'finished']),
            '*/applications/new-app' => function () use ($app, &$targetStatus) {
                return Http::response(['description' => 'Olympra managed '.$app->id, 'status' => $targetStatus, 'destination' => ['server' => ['uuid' => 'host-192-168-40-24']]]);
            }]);
        $commands = [];
        $this->mock(RoutingTransport::class)->shouldReceive('send')->times(3)->andReturnUsing(function ($settings, $payload) use ($app, $move, &$commands): array {
            $commands[] = $payload;
            $this->assertSame('finalizing_route', $move->fresh()->state);
            $this->assertSame($payload, $move->fresh()->plan['routeCutover']['payload']);
            if (count($commands) === 1) {
                throw new \RuntimeException('Edge unavailable');
            }
            $this->assertSame($app->server_id, $app->fresh()->server_id);
            $this->assertSame('192.168.40.24', $payload['host']);

            return $this->ack($payload);
        });
        try {
            app(StackMover::class)->finish($move, $admin);
            $this->fail('Unconfirmed route must block cutover');
        } catch (\RuntimeException $error) {
            $this->assertSame('Edge unavailable', $error->getMessage());
        }
        $this->assertSame('finalizing_route', $move->fresh()->state);
        $this->assertNotSame($targetApp->server_id, $app->fresh()->server_id);
        $interrupt = true;
        StackMove::updating(function (StackMove $candidate) use (&$interrupt, $move): void {
            if ($interrupt && $candidate->id === $move->id && $candidate->state === 'completed') {
                throw new \RuntimeException('Interrupted after route switch');
            }
        });
        try {
            app(StackMover::class)->finish($move->fresh(), $admin);
            $this->fail('Expected an interruption after the edge acknowledged the route');
        } catch (\RuntimeException $error) {
            $this->assertSame('Interrupted after route switch', $error->getMessage());
        }
        $this->assertSame('finalizing_route', $move->fresh()->state);
        $this->assertSame('192.168.40.24', StackRoute::findOrFail($app->id)->applied_host);
        $this->assertSame($app->server_id, $app->fresh()->server_id);

        $interrupt = false;
        $targetStatus = 'running:unhealthy';
        try {
            app(StackMover::class)->finish($move->fresh(), $admin);
            $this->fail('An unhealthy target must block resuming the cutover');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertCount(2, $commands);
        $this->assertSame('finalizing_route', $move->fresh()->state);
        $targetStatus = 'running:healthy';
        app(StackMover::class)->finish($move->fresh(), $admin);
        $this->assertSame([$commands[0], $commands[0], $commands[0]], $commands);
        $this->assertSame(1, StackRoute::findOrFail($app->id)->sequence);
        $this->assertSame($targetApp->server_id, $app->fresh()->server_id);
        $this->assertSame('portal.apps.example.test', StackRoute::find($app->id)->domain);
        $this->assertSame('192.168.40.24', StackRoute::find($app->id)->applied_host);
        $this->assertSame('completed', $move->fresh()->state);
    }

    public function test_recovery_repoints_the_domain_to_the_original_host(): void
    {
        $admin = $this->actor('admin');
        $app = $this->stack($admin);
        $target = $this->stack($admin, '192.168.40.24');
        app(StackRouting::class)->reserve($app, 'portal.apps.example.test');
        StackRoute::find($app->id)->update(['sequence' => 1, 'state' => 'configured', 'applied_host' => '192.168.40.24']);
        $move = StackMove::create(['application_id' => $app->id, 'source_id' => $app->server_id, 'target_id' => $target->server_id, 'target_port' => $app->port,
            'user_id' => $admin->id, 'state' => 'finalizing_route', 'plan' => ['origin' => app(CoolifyClient::class)->origin(), 'sourceHost' => '192.168.40.23', 'targetHost' => '192.168.40.24', 'sourceUuid' => $app->provider_uuid, 'targetUuid' => 'target-app', 'automatic' => true,
                'routeCutover' => ['edge' => app(StackRouting::class)->fingerprint(app(StackRouting::class)->active()), 'payload' => ['sequence' => 1, 'host' => '192.168.40.24']]]]);
        Http::fake(['*/applications/target-app/stop' => Http::response([])]);
        $volumes = $this->mock(StackVolumes::class);
        $volumes->shouldReceive('inspect')->withArgs(fn ($server, $uuid) => $server->id === $target->server_id && $uuid === 'target-app')
            ->times(3)->andReturn(['running' => 0]);
        $volumes->shouldReceive('inspect')->withArgs(fn ($server, $uuid) => $server->id === $app->server_id && $uuid === $app->provider_uuid)
            ->times(3)->andReturn(['running' => 0], ['running' => 0], ['running' => 1]);
        $integration = $this->mock(CoolifyIntegration::class);
        $integration->shouldReceive('action')->once()->ordered()->withArgs(fn ($candidate, $action) => $candidate->id === $app->id && $action === 'start')
            ->andThrow(new HttpException(502, 'Coolify niet bereikbaar'));
        $integration->shouldReceive('action')->once()->ordered()->withArgs(fn ($candidate, $action) => $candidate->id === $app->id && $action === 'start')->andReturn([]);
        $integration->shouldReceive('remote')->once()->withArgs(fn ($candidate) => $candidate->id === $app->id)->andReturn(['status' => 'running:healthy']);
        $this->mock(RoutingTransport::class)->shouldReceive('send')->once()->andReturnUsing(function ($settings, $payload): array {
            $this->assertSame('192.168.40.23', $payload['host']);
            $this->assertSame(2, $payload['sequence']);

            return $this->ack($payload);
        });
        try {
            app(StackMover::class)->recover($move, $admin);
            $this->fail('De mislukte startopdracht had gemeld moeten worden.');
        } catch (HttpException $error) {
            $this->assertSame(502, $error->getStatusCode());
        }
        $this->assertSame('recovering_source', $move->fresh()->state);
        app(StackMover::class)->recover($move->fresh(), $admin);
        $this->assertSame('verifying_source', $move->fresh()->state);
        $this->assertSame('192.168.40.24', StackRoute::find($app->id)->applied_host);
        app(StackMover::class)->recover($move->fresh(), $admin);
        $this->assertSame('192.168.40.23', StackRoute::find($app->id)->applied_host);
        $this->assertSame('cancelled', $move->fresh()->state);
    }

    public function test_concurrent_cloudflare_change_is_rejected_without_writing(): void
    {
        $input = $this->cloudflareInput();
        $reads = 0;
        Http::fake(function ($request) use ($input, &$reads) {
            $this->assertSame('GET', $request->method());
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/dns_records')) {
                $result = [];
            } elseif (str_ends_with($path, '/configurations')) {
                $result = ['source' => 'cloudflare', 'version' => ++$reads, 'config' => ['ingress' => [['service' => 'http_status:404']]]];
            } else {
                $result = ['name' => 'example.test', 'status' => 'active', 'account' => ['id' => $input['accountId']]];
            }

            return Http::response(['success' => true, 'result' => $result]);
        });
        $this->actingAs($this->actor('admin'))->postJson('/api/routing/cloudflare', $input)->assertConflict();
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_internal_route_works_without_cloudflare_and_cannot_be_published_without_permission(): void
    {
        $settings = app(StackRouting::class)->settings();
        Setting::saveCurrent([...Setting::current(), 'routing' => [...$settings, 'cloudflareReady' => false, 'allowExternal' => false]]);
        $owner = $this->actor();
        $app = $this->stack($owner);
        $this->actingAs($owner)->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => 'internal.apps.example.test', 'exposure' => 'internal'])->assertOk()->assertJsonPath('exposure', 'internal');
        $this->mock(RoutingTransport::class)->shouldReceive('send')->once()->andReturnUsing(fn ($settings, $payload) => $this->ack($payload));
        app(StackRouting::class)->apply($app);
        $this->assertSame('internal', StackRoute::find($app->id)->applied_exposure);
        $this->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => 'internal.apps.example.test', 'exposure' => 'external', 'publish' => true])->assertUnprocessable();
        $this->assertSame('internal', StackRoute::find($app->id)->exposure);
    }

    public function test_external_to_internal_switch_is_immediate_and_reports_an_unconfirmed_old_public_route(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $route = app(StackRouting::class)->reserve($app, 'portal.apps.example.test', 'external');
        $transport = $this->mock(RoutingTransport::class);
        $transport->shouldReceive('send')->once()->andReturnUsing(fn ($settings, $payload) => $this->ack($payload));
        app(StackRouting::class)->apply($app);
        $transport->shouldReceive('send')->once()->andThrow(new HttpException(502, 'Route not confirmed'));
        $this->actingAs($owner)->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => $route->domain, 'exposure' => 'internal'])->assertStatus(502);
        $this->assertSame('internal', $route->fresh()->exposure);
        $this->assertSame('external', $route->fresh()->applied_exposure);
        $this->assertSame('failed', $route->fresh()->state);
        $transport->shouldReceive('send')->once()->andReturnUsing(function ($settings, $payload): array {
            $this->assertSame('internal', $payload['exposure']);

            return $this->ack($payload);
        });
        $this->putJson('/api/stacks/'.$app->id.'/domain', ['domain' => $route->domain, 'exposure' => 'internal'])->assertOk()->assertJsonPath('appliedExposure', 'internal')->assertJsonPath('state', 'configured');
    }

    public function test_tunnel_cannot_be_configured_to_use_the_internal_entrypoint_port(): void
    {
        $this->actingAs($this->actor('admin'))->postJson('/api/routing/cloudflare', [...$this->cloudflareInput(), 'service' => 'http://traefik:8089'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_changed_backend_identity_is_rejected_before_route_write(): void
    {
        $app = $this->stack($this->actor());
        app(StackRouting::class)->reserve($app, 'portal.apps.example.test');
        ManagedServer::find($app->server_id)->update(['host' => '192.168.40.99']);
        $this->mock(RoutingTransport::class)->shouldNotReceive('send');
        try {
            app(StackRouting::class)->apply($app);
            $this->fail('Changed backend identity must be rejected');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertSame(0, StackRoute::find($app->id)->sequence);
    }

    private function cloudflareInput(): array
    {
        return ['confirm' => true, 'token' => 'transient-cloudflare-fixture', 'accountId' => str_repeat('a', 32), 'zoneId' => str_repeat('b', 32),
            'tunnelId' => '11111111-1111-4111-8111-111111111111', 'service' => 'http://traefik:8088'];
    }

    public function test_admin_can_confirm_one_existing_hostname_without_cloudflare_api_access(): void
    {
        $settings = [...$this->configure(), 'cloudflareReady' => false];
        Setting::saveCurrent([...Setting::current(), 'routing' => $settings]);
        Http::fake();
        $input = ['confirm' => true, 'existingOnly' => true, 'service' => 'http://traefik:80'];
        $this->actingAs($this->actor())->postJson('/api/routing/cloudflare', [...$input, 'hostname' => 'agent.apps.example.test'])->assertForbidden();
        $this->actingAs($this->actor('admin'))->postJson('/api/routing/cloudflare', $input)->assertUnprocessable();
        $this->postJson('/api/routing/cloudflare', [...$input, 'hostname' => '*.apps.example.test'])->assertUnprocessable();
        $this->postJson('/api/routing/cloudflare', [...$input, 'hostname' => 'agent.apps.example.test'])->assertOk()
            ->assertJsonPath('operatorConfirmed', true);
        $routing = app(StackRouting::class);
        $this->assertSame('agent.apps.example.test', $routing->domain('agent.apps.example.test', 'external'));
        $this->assertTrue($routing->settings()['cloudflareReady']);
        Http::assertNothingSent();
    }

    public function test_existing_cloudflare_hostname_on_port_80_enables_only_its_traefik_route(): void
    {
        $settings = [...$this->configure(), 'cloudflareReady' => false];
        Setting::saveCurrent([...Setting::current(), 'routing' => $settings]);
        $input = [...$this->cloudflareInput(), 'hostname' => 'agent.apps.example.test', 'service' => 'http://traefik:80'];
        $rule = ['hostname' => $input['hostname'], 'service' => $input['service']];
        Http::fake([
            '*/zones/'.$input['zoneId'] => Http::response(['success' => true, 'result' => ['name' => 'example.test', 'status' => 'active', 'account' => ['id' => $input['accountId']]]]),
            '*/configurations' => Http::response(['success' => true, 'result' => ['source' => 'cloudflare', 'config' => ['ingress' => [$rule, ['service' => 'http_status:404']]]]]),
            '*/dns_records?*' => Http::response(['success' => true, 'result' => [[
                'name' => $input['hostname'], 'type' => 'CNAME', 'content' => $input['tunnelId'].'.cfargotunnel.com', 'proxied' => true,
            ]]]),
        ]);
        $admin = $this->actor('admin');
        $this->actingAs($admin)->postJson('/api/routing/cloudflare', $input)
            ->assertOk()->assertJsonPath('hostname', $input['hostname'])->assertJsonMissingPath('token');
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertArrayNotHasKey('token', Setting::current()['routing']['cloudflare']);
        $app = $this->stack($admin);
        $this->putJson('/api/stacks/'.$app->id.'/domain', [
            'domain' => 'other.apps.example.test', 'exposure' => 'external', 'publish' => true,
        ])->assertUnprocessable();
        $routing = app(StackRouting::class);
        $routing->reserve($app, $input['hostname'], 'external');
        $this->mock(RoutingTransport::class)->shouldReceive('send')->once()
            ->withArgs(fn ($edge, $payload) => $edge['entryPoint'] === 'web' && $payload === [
                'action' => 'apply', 'stack' => $app->id, 'sequence' => 1, 'exposure' => 'external',
                'domain' => $input['hostname'], 'host' => '192.168.40.23', 'port' => 20080,
            ])->andReturnUsing(fn ($edge, $payload) => $this->ack($payload));
        $routing->apply($app, firstPublication: true);
        $this->assertSame('configured', StackRoute::findOrFail($app->id)->state);
    }

    public function test_cloudflare_adds_a_scoped_wildcard_preserves_other_routes_and_never_stores_the_token(): void
    {
        $input = $this->cloudflareInput();
        $original = ['ingress' => [['hostname' => 'old.example.test', 'service' => 'http://old-app:80', 'originRequest' => ['connectTimeout' => 10]], ['service' => 'http_status:404']], 'originRequest' => ['connectTimeout' => 30]];
        $config = $original;
        $dns = [];
        $writes = 0;
        Http::fake(function ($request) use (&$config, &$dns, &$writes, $input) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();
            $this->assertSame('Bearer '.$input['token'], $request->header('Authorization')[0]);
            if ($method !== 'GET') {
                $writes++;
            }
            if (str_ends_with($path, '/zones/'.$input['zoneId'])) {
                $result = ['name' => 'example.test', 'status' => 'active', 'account' => ['id' => $input['accountId']]];
            } elseif (str_ends_with($path, '/configurations')) {
                if ($method === 'PUT') {
                    $config = $request['config'];
                } $result = ['source' => 'cloudflare', 'version' => 1, 'config' => $config];
            } elseif (str_ends_with($path, '/dns_records')) {
                if ($method === 'POST') {
                    $dns = [$request->data()];
                } $result = $dns;
            } else {
                throw new \RuntimeException('Unexpected Cloudflare endpoint');
            }

            return Http::response(['success' => true, 'result' => $result]);
        });
        $this->actingAs($this->actor('admin'))->postJson('/api/routing/cloudflare', $input)->assertOk()->assertJsonPath('wildcard', '*.apps.example.test');
        $this->assertSame($original['ingress'], array_slice($config['ingress'], 1));
        $this->assertSame($original['originRequest'], $config['originRequest']);
        $this->assertSame('http://traefik:8088', $config['ingress'][0]['service']);
        $this->assertSame(2, $writes);
        $this->assertStringNotContainsString($input['token'], json_encode(Setting::current()));
        $this->postJson('/api/routing/cloudflare', $input)->assertOk();
        $this->assertSame(2, $writes);
    }

    public function test_cloudflare_rejects_conflicting_dns_before_any_write(): void
    {
        $input = $this->cloudflareInput();
        Http::fake(function ($request) use ($input) {
            $this->assertSame('GET', $request->method());
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/dns_records')) {
                $result = [['type' => 'A', 'content' => '192.0.2.1', 'proxied' => true]];
            } elseif (str_ends_with($path, '/configurations')) {
                $result = ['source' => 'cloudflare', 'config' => ['ingress' => [['service' => 'http_status:404']]]];
            } else {
                $result = ['name' => 'example.test', 'status' => 'active', 'account' => ['id' => $input['accountId']]];
            }

            return Http::response(['success' => true, 'result' => $result]);
        });
        $this->actingAs($this->actor('admin'))->postJson('/api/routing/cloudflare', $input)->assertConflict();
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }
}
