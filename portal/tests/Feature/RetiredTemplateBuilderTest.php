<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RetiredTemplateBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_template_creation_endpoint_is_removed(): void
    {
        Setting::saveCurrent(Setting::current());
        $this->actingAs(User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin']))->postJson('/api/proxmox/templates', [])->assertNotFound();
    }

    public function test_retirement_preserves_vm_jobs_and_historical_results(): void
    {
        $user = User::factory()->create();
        $rows = [];
        foreach ([['template', 'queued'], ['template', 'running'], ['vm', 'queued'], ['template', 'failed']] as $index => [$kind,$state]) {
            $rows[] = VmProvision::create(['user_id' => $user->id, 'cluster_key' => str_repeat('a', 64), 'vmid' => 9000 + $index, 'plan' => ['kind' => $kind, 'name' => 'test'], 'state' => $state, 'stage' => 'checking', 'result' => ['message' => 'historical']]);
        }
        foreach (['templates', 'provisioning'] as $queue) {
            DB::table('jobs')->insert(['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
        }
        $migration = require glob(database_path('migrations/*retire_cloudimage_template_builder.php'))[0];
        $migration->up();
        $migration->up();
        $this->assertSame('interrupted', $rows[0]->fresh()->state);
        $this->assertSame('interrupted', $rows[1]->fresh()->state);
        $this->assertSame('queued', $rows[2]->fresh()->state);
        $this->assertSame('failed', $rows[3]->fresh()->state);
        $this->assertSame('historical', $rows[0]->fresh()->result['message']);
        $this->assertDatabaseMissing('jobs', ['queue' => 'templates']);
        $this->assertDatabaseHas('jobs', ['queue' => 'provisioning']);
        $this->assertDatabaseCount('managed_servers', 0);
    }
}
