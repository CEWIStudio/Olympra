<?php

namespace Tests\Feature;

use App\Jobs\RunDeployment;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Services\Identity;
use App\Services\Target;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InventoryRefreshTest extends TestCase
{
    use RefreshDatabase;

    private function environment(): ManagedServer
    {
        $this->freezeTime();
        $this->actingAs(User::factory()->create(['subject' => 'local:admin', 'role' => 'admin']));
        Queue::fake();
        Setting::saveCurrent([...Setting::current(), 'inventory' => ['enabled' => true, 'intervalMinutes' => 1]]);

        return ManagedServer::create(['name' => 'VM', 'host' => '192.0.2.50', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
    }

    public function test_inventory_requests_reuse_the_same_pending_task_across_manual_and_automatic_calls(): void
    {
        $server = $this->environment();
        $url = '/api/servers/'.$server->id.'/refresh';
        $id = $this->postJson($url, ['automatic' => true])->assertAccepted()->assertJsonPath('state', 'queued')->json('id');
        $this->postJson($url, ['automatic' => true])->assertAccepted()->assertJsonPath('id', $id);
        Deployment::findOrFail($id)->update(['state' => 'running']);
        $this->postJson($url)->assertAccepted()->assertJsonPath('id', $id)->assertJsonPath('state', 'running');
        Queue::assertPushed(RunDeployment::class, 1);
        $this->assertDatabaseCount('deployments', 1);
    }

    public function test_recent_snapshot_skips_collection_until_due_and_manual_collection_can_force_it(): void
    {
        $server = $this->environment();
        $server->update(['snapshot' => ['observedAt' => now()->toIso8601String(), 'containers' => []]]);
        $url = '/api/servers/'.$server->id.'/refresh';
        $this->postJson($url, ['automatic' => true])->assertOk()->assertJsonPath('state', 'fresh');
        Queue::assertNothingPushed();
        $this->travel(61)->seconds();
        $this->postJson($url, ['automatic' => true])->assertAccepted();
        $job = Deployment::firstOrFail();
        $job->update(['state' => 'succeeded']);
        $this->postJson($url)->assertAccepted();
        Queue::assertPushed(RunDeployment::class, 2);
    }

    public function test_failed_inventory_has_cooldown_and_busy_server_does_not_collect(): void
    {
        $server = $this->environment();
        $url = '/api/servers/'.$server->id.'/refresh';
        $id = $this->postJson($url, ['automatic' => true])->assertAccepted()->json('id');
        Deployment::findOrFail($id)->update(['state' => 'failed']);
        $this->postJson($url, ['automatic' => true])->assertOk()->assertJsonPath('state', 'cooldown');
        $this->travel(61)->seconds();
        Deployment::create(['server_id' => $server->id, 'user_id' => auth()->id(), 'action' => 'deploy', 'state' => 'running']);
        $this->postJson($url, ['automatic' => true])->assertOk()->assertJsonPath('state', 'busy')->assertJsonPath('id', null);
        $this->postJson($url)->assertConflict();
        Queue::assertPushed(RunDeployment::class, 1);
    }

    public function test_read_only_and_unassigned_users_cannot_trigger_collection(): void
    {
        $server = $this->environment();
        $url = '/api/servers/'.$server->id.'/refresh';
        $viewer = User::factory()->create(['subject' => 'local:viewer', 'role' => 'viewer']);
        $server->update(['subjects' => [$viewer->subject]]);
        $this->actingAs($viewer)->postJson($url, ['automatic' => true])->assertForbidden();
        $this->getJson('/api/servers/'.$server->id)->assertOk();
        $other = User::factory()->create(['subject' => 'local:operator', 'role' => 'operator']);
        $this->actingAs($other)->postJson($url, ['automatic' => true])->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_worker_stores_new_inventory_and_invalid_guest_timestamp_does_not_block_refresh(): void
    {
        $server = $this->environment();
        $server->update(['snapshot' => ['observedAt' => 'invalid']]);
        $id = $this->postJson('/api/servers/'.$server->id.'/refresh', ['automatic' => true])->assertAccepted()->json('id');
        $snapshot = ['observedAt' => now()->toIso8601String(), 'containers' => [['Names' => 'new-container']], 'packages' => [['curl', '1']], 'services' => [['unit' => 'ssh.service', 'active' => 'active']]];
        $target = $this->mock(Target::class);
        $target->shouldReceive('run')->once()->withArgs(fn ($host, $payload) => $host->id === $server->id && $payload === ['action' => 'inventory'])->andReturn($snapshot);
        (new RunDeployment($id))->handle($target, app(Identity::class));
        $this->assertSame('succeeded', Deployment::findOrFail($id)->state);
        $this->getJson('/api/servers/'.$server->id)->assertOk()->assertJsonPath('snapshot.containers.0.Names', 'new-container')->assertJsonPath('snapshot.services.0.unit', 'ssh.service');
    }
}
