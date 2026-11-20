<?php

namespace Tests\Feature;

use App\Jobs\RunDeployment;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Services\Identity;
use App\Services\InventoryCollection;
use App\Services\Target;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BackgroundInventoryTest extends TestCase
{
    use RefreshDatabase;

    private function server(): ManagedServer
    {
        return ManagedServer::create(['name' => 'Background VM', 'host' => '192.0.2.50', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
    }

    public function test_scheduler_queues_and_collects_without_any_user_or_authentik_session(): void
    {
        Queue::fake();
        $server = $this->server();
        $this->artisan('olympra:inventory-collect')->expectsOutput('Inventarisatietaken ingepland: 1')->assertSuccessful();
        $this->artisan('olympra:inventory-collect')->expectsOutput('Inventarisatietaken ingepland: 0')->assertSuccessful();
        $job = Deployment::firstOrFail();
        $this->assertNull($job->user_id);
        $this->assertTrue($job->background_inventory);
        $this->assertDatabaseCount('users', 0);
        Queue::assertPushed(RunDeployment::class, 1);
        $identity = $this->mock(Identity::class);
        $identity->shouldNotReceive('refresh');
        $snapshot = ['observedAt' => now()->toIso8601String(), 'containers' => [['Names' => 'new-web']], 'packages' => [], 'services' => []];
        $target = $this->mock(Target::class);
        $target->shouldReceive('run')->once()->withArgs(fn ($host, $payload) => $host->id === $server->id && $payload === ['action' => 'inventory'])->andReturn($snapshot);
        (new RunDeployment($job->id))->handle($target, $identity);
        $this->assertSame('succeeded', $job->fresh()->state);
        $this->assertSame($snapshot, $server->fresh()->snapshot);
        $this->assertTrue(AuditEvent::where('actor', 'system:inventory')->where('action', 'job.succeeded')->exists());
    }

    public function test_interval_and_recent_attempts_determine_when_collection_is_due(): void
    {
        $this->freezeTime();
        Queue::fake();
        $this->server();
        $collector = app(InventoryCollection::class);
        $this->assertSame(5, $collector->settings()['intervalMinutes']);
        $this->assertSame(1, $collector->collectDue());
        Deployment::firstOrFail()->update(['state' => 'failed']);
        $this->travel(299)->seconds();
        $this->assertSame(0, $collector->collectDue());
        $this->travel(2)->seconds();
        $this->assertSame(1, $collector->collectDue());
        Queue::assertPushed(RunDeployment::class, 2);
        Deployment::where('state', 'queued')->update(['state' => 'succeeded']);
        Setting::saveCurrent([...Setting::current(), 'inventory' => ['enabled' => true, 'intervalMinutes' => 10]]);
        $this->travel(301)->seconds();
        $this->assertSame(0, $collector->collectDue());
        $this->travel(300)->seconds();
        $this->assertSame(1, $collector->collectDue());
    }

    public function test_disabling_background_collection_cancels_queued_system_work_but_allows_manual_refresh(): void
    {
        Queue::fake();
        $server = $this->server();
        app(InventoryCollection::class)->collectDue();
        $job = Deployment::firstOrFail();
        Setting::saveCurrent([...Setting::current(), 'inventory' => ['enabled' => false, 'intervalMinutes' => 5]]);
        $this->assertSame(0, app(InventoryCollection::class)->collectDue());
        $target = $this->mock(Target::class);
        $target->shouldNotReceive('run');
        $identity = \Mockery::mock(Identity::class);
        $identity->shouldNotReceive('refresh');
        (new RunDeployment($job->id))->handle($target, $identity);
        $this->assertSame('cancelled', $job->fresh()->state);
        $user = User::factory()->create(['subject' => 'local:admin', 'role' => 'admin']);
        $this->actingAs($user);
        $id = $this->postJson('/api/servers/'.$server->id.'/refresh')->assertAccepted()->json('id');
        $this->assertFalse(Deployment::findOrFail($id)->background_inventory);
        $this->assertSame($user->id, Deployment::findOrFail($id)->user_id);
    }

    public function test_system_context_cannot_be_used_for_deployment_or_user_attributed_jobs(): void
    {
        $server = $this->server();
        $target = $this->mock(Target::class);
        $target->shouldNotReceive('run');
        $identity = $this->mock(Identity::class);
        $identity->shouldNotReceive('refresh');
        $job = Deployment::create(['server_id' => $server->id, 'action' => 'deploy', 'state' => 'queued', 'background_inventory' => true]);
        (new RunDeployment($job->id))->handle($target, $identity);
        $this->assertSame('failed', $job->fresh()->state);
        $actor = User::factory()->create();
        $job = Deployment::create(['server_id' => $server->id, 'user_id' => $actor->id, 'action' => 'inventory', 'state' => 'queued', 'background_inventory' => true]);
        (new RunDeployment($job->id))->handle($target, $identity);
        $this->assertSame('failed', $job->fresh()->state);
    }

    public function test_settings_are_admin_only_validated_and_preserve_other_configuration(): void
    {
        Queue::fake();
        Setting::saveCurrent([...Setting::current(), 'gitlabUrl' => 'https://gitlab.example.test']);
        $this->getJson('/api/inventory/settings')->assertUnauthorized();
        $viewer = User::factory()->create(['subject' => 'local:viewer', 'role' => 'viewer']);
        $this->actingAs($viewer)->getJson('/api/inventory/settings')->assertForbidden();
        $this->postJson('/api/inventory/settings', ['enabled' => true, 'intervalMinutes' => 1])->assertForbidden();
        $admin = User::factory()->create(['subject' => 'local:admin', 'role' => 'admin']);
        $this->actingAs($admin);
        foreach ([0, 1441, 1.5] as $invalid) {
            $this->postJson('/api/inventory/settings', ['enabled' => true, 'intervalMinutes' => $invalid])->assertUnprocessable();
        }
        $this->postJson('/api/inventory/settings', ['enabled' => true, 'intervalMinutes' => 15])->assertOk();
        $this->getJson('/api/inventory/settings')->assertJsonPath('intervalMinutes', 15)->assertJsonPath('enabled', true);
        $this->assertSame('https://gitlab.example.test', Setting::current()['gitlabUrl']);
        Queue::assertNothingPushed();
    }

    public function test_existing_busy_server_is_not_queued_and_api_cannot_choose_system_context(): void
    {
        Queue::fake();
        $server = $this->server();
        $actor = User::factory()->create(['subject' => 'local:admin', 'role' => 'admin']);
        Deployment::create(['server_id' => $server->id, 'user_id' => $actor->id, 'action' => 'deploy', 'state' => 'running']);
        $this->assertSame(0, app(InventoryCollection::class)->collectDue());
        Queue::assertNothingPushed();
        Deployment::query()->update(['state' => 'succeeded']);
        $id = $this->actingAs($actor)->postJson('/api/servers/'.$server->id.'/refresh', ['background_inventory' => true, 'user_id' => null])->assertAccepted()->json('id');
        $job = Deployment::findOrFail($id);
        $this->assertSame($actor->id, $job->user_id);
        $this->assertFalse($job->background_inventory);
    }

    public function test_schema_upgrade_preserves_existing_jobs_and_refuses_lossy_rollback(): void
    {
        $server = $this->server();
        $user = User::factory()->create();
        $job = Deployment::create(['server_id' => $server->id, 'user_id' => $user->id, 'action' => 'inventory', 'state' => 'succeeded']);
        $migration = require database_path('migrations/2026_11_17_164125_add_background_inventory_to_deployments.php');
        $migration->down();
        $migration->up();
        $this->assertSame($user->id, $job->fresh()->user_id);
        $this->assertFalse($job->fresh()->background_inventory);
        Deployment::create(['server_id' => $server->id, 'action' => 'inventory', 'state' => 'succeeded', 'background_inventory' => true]);
        try {
            $migration->down();
            $this->fail('Lossy rollback accepted');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Achtergrondinventarishistorie', $error->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('deployments', 'background_inventory'));
        $this->assertDatabaseCount('deployments', 2);
    }
}
