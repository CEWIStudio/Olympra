<?php

namespace Tests\Feature;

use App\Jobs\MoveCoolifyStack;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\GitlabAccount;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\StackMove;
use App\Models\User;
use App\Services\CoolifyClient;
use App\Services\CoolifyIntegration;
use App\Services\StackMover;
use App\Services\StackRouting;
use App\Services\StackVolumes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StackMoveTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Application $stackApplication;

    private ManagedServer $target;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Setting::saveCurrent([...Setting::current(), 'coolify' => ['enabled' => true, 'token' => 'fixture', 'installation' => str_repeat('a', 64)]]);
        $this->admin = User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => 'admin', 'managed_locally' => true, 'local_login_enabled' => true]);
        $source = $this->server('source');
        $this->target = $this->server('target');
        $this->stackApplication = Application::create(['server_id' => $source->id, 'user_id' => $this->admin->id, 'slug' => 'web', 'project' => 42, 'port' => 20080, 'container_port' => 8080,
            'engine' => 'coolify', 'provider_uuid' => 'sourceapp', 'provider_data' => ['origin' => app(CoolifyClient::class)->origin(), 'branch' => 'main', 'buildPack' => 'dockerfile', 'path' => '/Dockerfile', 'key' => 'repositorykey', 'environment' => ['DB_PASSWORD' => 'do-not-expose']]]);
        Deployment::create(['server_id' => $source->id, 'application_id' => $this->stackApplication->id, 'user_id' => $this->admin->id, 'state' => 'succeeded', 'action' => 'deploy', 'sha' => str_repeat('d', 40)]);
    }

    public function test_pending_resource_changes_block_move_planning_before_provider_requests(): void
    {
        $app = $this->stackApplication;
        $app->update(['provider_data' => [...$app->provider_data, 'resources' => ['memoryMiB' => 512, 'cpus' => 1, 'pids' => 128]]]);
        Http::preventStrayRequests();
        try {
            app(StackMover::class)->plan($app, $this->target, $this->admin);
            $this->fail('Unapplied limits must block the move.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        Http::assertNothingSent();
    }

    private function server(string $name): ManagedServer
    {
        return ManagedServer::create(['name' => $name, 'host' => $name === 'source' ? '192.0.2.10' : '192.0.2.11', 'port' => 22, 'ssh_user' => 'olympra-apps', 'ansible_ready' => true, 'groups' => [], 'subjects' => [],
            'coolify' => ['state' => 'ready', 'uuid' => $name, 'project' => $name.'project', 'host' => $name === 'source' ? '192.0.2.10' : '192.0.2.11', 'environment' => 'test', 'origin' => app(CoolifyClient::class)->origin()]]);
    }

    private function plan(): StackMove
    {
        return StackMove::create(['application_id' => $this->stackApplication->id, 'source_id' => $this->stackApplication->server_id, 'target_id' => $this->target->id, 'target_port' => 20080, 'user_id' => $this->admin->id, 'state' => 'planned',
            'plan' => ['origin' => app(CoolifyClient::class)->origin(), 'fingerprint' => app(StackMover::class)->fingerprint($this->stackApplication), 'sourceUuid' => 'sourceapp',
                'sourceHost' => '192.0.2.10', 'targetHost' => '192.0.2.11', 'sha' => str_repeat('d', 40), 'config' => $this->stackApplication->provider_data,
                'environment' => [['key' => 'DB_PASSWORD', 'value' => 'do-not-expose']], 'volumes' => ['volumes' => [['name' => 'sourceapp_data', 'suffix' => 'data', 'bytes' => 1024]]],
                'automatic' => false, 'expiresAt' => now()->addMinutes(15)->toIso8601String()]]);
    }

    public function test_only_super_users_can_plan_execute_inspect_or_complete_a_move(): void
    {
        $move = $this->plan();
        foreach (['viewer', 'operator'] as $role) {
            $actor = User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'managed_locally' => true, 'local_login_enabled' => true]);
            $this->actingAs($actor)->postJson('/api/stacks/'.$this->stackApplication->id.'/move-plan', ['targetId' => $this->target->id])->assertForbidden();
            $this->postJson('/api/stack-moves/'.$move->id.'/execute', ['confirm' => true, 'downtimeAccepted' => true])->assertForbidden();
            $this->getJson('/api/stack-moves/'.$move->id)->assertForbidden();
            $this->postJson('/api/stack-moves/'.$move->id.'/finish', ['confirm' => true, 'applicationChecked' => true])->assertForbidden();
            $this->postJson('/api/stack-moves/'.$move->id.'/recover', ['confirm' => true, 'discardTargetChanges' => true])->assertForbidden();
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_execution_requires_confirmation_preserves_secrets_and_freezes_normal_stack_actions(): void
    {
        $move = $this->plan();
        $this->actingAs($this->admin);
        $response = $this->getJson('/api/stack-moves/'.$move->id)->assertOk();
        $this->assertStringNotContainsString('do-not-expose', $response->getContent());
        $this->postJson('/api/stack-moves/'.$move->id.'/execute', ['confirm' => true])->assertUnprocessable();
        $this->postJson('/api/stack-moves/'.$move->id.'/execute', ['confirm' => true, 'downtimeAccepted' => true])->assertAccepted()->assertJsonPath('state', 'queued');
        Queue::assertPushed(MoveCoolifyStack::class);
        $this->postJson('/api/stacks/'.$this->stackApplication->id.'/actions', ['action' => 'stop'])->assertConflict();
        $this->putJson('/api/stacks/'.$this->stackApplication->id.'/environment', ['variables' => []])->assertConflict();
        $this->assertFalse($this->stackApplication->fresh()->auto_deploy);
        $this->assertSame('sourceapp', $this->stackApplication->fresh()->provider_uuid);
        Http::assertNothingSent();
    }

    public function test_stale_plan_is_rejected_before_any_provider_mutation(): void
    {
        $move = $this->plan();
        $this->stackApplication->update(['provider_data' => [...$this->stackApplication->provider_data, 'environment' => ['DB_PASSWORD' => 'changed']]]);
        $this->actingAs($this->admin)->postJson('/api/stack-moves/'.$move->id.'/execute', ['confirm' => true, 'downtimeAccepted' => true])->assertConflict();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_cutover_requires_healthy_correct_target_and_retains_source_history_and_acl(): void
    {
        $move = $this->plan();
        $move->update(['state' => 'awaiting_verification', 'plan' => [...$move->plan, 'targetUuid' => 'targetapp', 'targetDestination' => 'destinationtarget', 'deployment' => 'deploymenttarget']]);
        $access = [(string) $this->admin->id => 'view'];
        $this->stackApplication->update(['provider_data' => [...$this->stackApplication->provider_data, 'access' => $access, 'migration' => $move->id]]);
        $this->mock(StackVolumes::class)->shouldReceive('observedImages')->once()->andReturn([]);
        Http::fake([
            '*/deployments/deploymenttarget' => Http::response(['status' => 'finished', 'deployment_uuid' => 'deploymenttarget']),
            '*/applications/targetapp' => Http::response(['description' => 'Olympra managed '.$this->stackApplication->id, 'status' => 'running:healthy', 'destination' => ['server' => ['uuid' => 'target']]]),
        ]);
        $this->actingAs($this->admin)->postJson('/api/stack-moves/'.$move->id.'/finish', ['confirm' => true])->assertUnprocessable();
        $this->postJson('/api/stack-moves/'.$move->id.'/finish', ['confirm' => true, 'applicationChecked' => true])->assertOk()->assertJsonPath('state', 'completed');
        $this->assertSame($this->target->id, $this->stackApplication->fresh()->server_id);
        $this->assertSame('targetapp', $this->stackApplication->fresh()->provider_uuid);
        $this->assertSame($access, $this->stackApplication->fresh()->provider_data['access']);
        $this->assertTrue($move->fresh()->result['oldStackRetained']);
        $this->assertSame('sourceapp', $move->fresh()->plan['sourceUuid']);
        $this->assertDatabaseHas('deployments', ['application_id' => $this->stackApplication->id, 'server_id' => $this->target->id,
            'sha' => $move->plan['sha'], 'state' => 'succeeded']);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_source_is_stopped_and_volumes_verified_before_target_deployment_without_cutover(): void
    {
        Setting::saveCurrent([...Setting::current(), 'gitlabUrl' => 'https://gitlab.example.test']);
        GitlabAccount::create(['user_id' => $this->admin->id, 'base' => 'https://gitlab.example.test', 'token' => 'fixture', 'username' => 'owner']);
        $move = $this->plan();
        $events = [];
        $integration = $this->mock(CoolifyIntegration::class);
        $integration->shouldReceive('remote')->once()->andReturn(['git_commit_sha' => str_repeat('d', 40)]);
        $integration->shouldReceive('assertServer')->once();
        $integration->shouldReceive('action')->once()->withArgs(function ($app, $action) use (&$events) {
            $events[] = $action;

            return $action === 'stop';
        })->andReturn(['ok' => true]);
        $volumes = $this->mock(StackVolumes::class);
        $volumes->shouldReceive('inspect')->once()->andReturnUsing(function () use (&$events, $move) {
            $this->assertSame(['stop'], $events);

            return ['running' => [], 'volumes' => $move->plan['volumes']['volumes']];
        });
        $volumes->shouldReceive('transfer')->once()->andReturnUsing(function () use (&$events) {
            $events[] = 'verified-copy';

            return ['sha256' => str_repeat('e', 64), 'bytes' => 1024];
        });
        Http::fake(function ($request) use (&$events) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/v4/projects/42') {
                return Http::response(['id' => 42, 'ssh_url_to_repo' => 'git@gitlab.example.test:team/demo.git']);
            }
            if ($path === '/api/v1/servers/target/destinations') {
                return Http::response(['uuid' => 'targetnetwork'], 201);
            }
            if ($path === '/api/v1/applications/private-deploy-key') {
                $this->assertFalse($request['instant_deploy']);
                $this->assertSame(str_repeat('d', 40), $request['git_commit_sha']);

                return Http::response(['uuid' => 'targetapp'], 201);
            }
            if ($path === '/api/v1/applications/targetapp/envs/bulk') {
                return Http::response(['ok' => true]);
            }
            if ($path === '/api/v1/deploy') {
                $this->assertSame(['stop', 'verified-copy'], $events);

                return Http::response(['deployments' => [['deployment_uuid' => 'targetdeployment']]]);
            }
            throw new \RuntimeException('Unexpected request');
        });
        app(StackMover::class)->run($move);
        $this->assertSame('awaiting_verification', $move->fresh()->state);
        $this->assertSame('sourceapp', $this->stackApplication->fresh()->provider_uuid);
        $this->assertSame('targetapp', $move->fresh()->plan['targetUuid']);
        $this->assertFalse($this->stackApplication->fresh()->auto_deploy);
    }

    public function test_recovery_waits_for_a_healthy_source_when_the_target_stop_response_is_lost(): void
    {
        $move = $this->plan();
        $move->update(['state' => 'finalizing_route', 'plan' => [...$move->plan, 'targetUuid' => 'targetapp', 'automatic' => true]]);
        $app = $this->stackApplication;
        $app->update(['auto_deploy' => false, 'provider_data' => [...$app->provider_data, 'migration' => $move->id, 'verifiedSha' => $move->plan['sha']]]);
        $sourceStatus = 'exited';
        $stopRequests = 0;
        Http::fake([
            '*/applications/targetapp/stop' => function () use (&$stopRequests) {
                $stopRequests++;

                return Http::failedConnection();
            },
            '*/servers/source' => Http::response(['ip' => '192.0.2.10', 'user' => 'olympra-coolify', 'settings' => ['is_reachable' => true, 'is_usable' => true]]),
            '*/applications/sourceapp/start' => Http::response(),
            '*/applications/sourceapp' => function () use (&$sourceStatus, $app, $move) {
                return Http::response(['description' => 'Olympra managed '.$app->id, 'destination' => ['server' => ['uuid' => 'source']],
                    'git_commit_sha' => $move->plan['sha'], 'status' => $sourceStatus]);
            },
        ]);
        $volumes = $this->mock(StackVolumes::class);
        $volumes->shouldReceive('inspect')->withArgs(fn (ManagedServer $server, string $uuid) => $server->id === $move->target_id && $uuid === 'targetapp')
            ->times(3)->andReturn(['running' => 0]);
        $volumes->shouldReceive('inspect')->withArgs(fn (ManagedServer $server, string $uuid) => $server->id === $move->source_id && $uuid === 'sourceapp')
            ->times(3)->andReturn(['running' => 0], ['running' => 1], ['running' => 1]);
        $routing = $this->mock(StackRouting::class);
        $routing->shouldReceive('shape')->andReturn(null);
        $routing->shouldReceive('apply')->once()->withArgs(function (Application $application, ManagedServer $server, StackMove $cutover, bool $restoreSource) use (&$sourceStatus, $move): bool {
            return $application->id === $move->application_id && $server->id === $move->source_id && $cutover->is($move) && $restoreSource && $sourceStatus === 'running:healthy';
        });
        $this->actingAs($this->admin);
        $url = '/api/stack-moves/'.$move->id.'/recover';
        $confirmation = ['confirm' => true, 'discardTargetChanges' => true];

        $this->postJson($url, $confirmation)->assertAccepted()->assertJsonPath('state', 'verifying_source');
        $sourceStatus = 'running:unhealthy';
        $this->postJson($url, $confirmation)->assertAccepted()->assertJsonPath('state', 'verifying_source');
        $this->assertSame($move->id, $app->fresh()->provider_data['migration']);
        $this->assertFalse($app->fresh()->auto_deploy);

        $sourceStatus = 'running:healthy';
        $this->postJson($url, $confirmation)->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertNotEmpty($move->fresh()->result['sourceVerifiedAt']);
        $this->assertNull($app->fresh()->provider_data['migration']);
        $this->assertTrue($app->fresh()->auto_deploy);
        $this->assertSame(1, $stopRequests);
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sourceapp/start')));
    }

    public function test_lost_target_stop_response_does_not_restart_the_source_while_the_target_runs(): void
    {
        $move = $this->plan();
        $move->update(['state' => 'awaiting_verification', 'plan' => [...$move->plan, 'targetUuid' => 'targetapp']]);
        Http::fake(['*/applications/targetapp/stop' => Http::failedConnection()]);
        $this->mock(StackVolumes::class)->shouldReceive('inspect')
            ->withArgs(fn (ManagedServer $server, string $uuid) => $server->id === $move->target_id && $uuid === 'targetapp')
            ->once()->andReturn(['running' => 1]);
        $this->mock(CoolifyIntegration::class)->shouldNotReceive('action');

        $this->actingAs($this->admin)->postJson('/api/stack-moves/'.$move->id.'/recover', ['confirm' => true, 'discardTargetChanges' => true])
            ->assertConflict();
        $this->assertSame('recovering_source', $move->fresh()->state);
    }

    public function test_revoked_super_user_never_starts_the_migration_job(): void
    {
        $move = $this->plan();
        $move->update(['state' => 'queued']);
        $this->admin->update(['role' => 'viewer']);
        $this->mock(StackMover::class)->shouldNotReceive('run');
        (new MoveCoolifyStack($move->id))->handle(app(StackMover::class));
        $this->assertSame('failed', $move->fresh()->state);
        Http::assertNothingSent();
    }
}
