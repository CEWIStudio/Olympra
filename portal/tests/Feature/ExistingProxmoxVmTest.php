<?php

namespace Tests\Feature;

use App\Models\ManagedServer;
use App\Models\User;
use App\Services\InventoryCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ExistingProxmoxVmTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_vm_starts_as_a_proxmox_only_registration(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['subject' => 'local:existing-vm-admin', 'role' => 'admin']);
        $server = ManagedServer::create([
            'name' => 'Existing VM', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps',
            'groups' => [], 'subjects' => [],
            'external_cluster' => str_repeat('a', 64), 'external_identity' => str_repeat('b', 64), 'external_vmid' => 1306,
        ]);

        $this->assertTrue($server->visibleTo($admin));
        $this->assertFalse($server->deployableBy($admin));
        $this->assertFalse($server->inventoryableBy($admin));
        $this->assertFalse($server->sshManageableBy($admin));
        $this->assertTrue($server->canPrepareExistingSsh($admin));
        $this->assertSame('disabled', app(InventoryCollection::class)->request($server, null, true)['state']);
        Queue::assertNothingPushed();

        $server->update(['external_inventory' => true]);
        $this->assertTrue($server->inventoryableBy($admin));
        $this->assertFalse($server->deployableBy($admin));

        $operator = User::factory()->create(['subject' => 'local:existing-vm-operator', 'role' => 'operator']);
        $server->update(['ansible_ready' => true]);
        $this->assertFalse($server->sshManageableBy($operator));
        $server->update(['subjects' => [$operator->subject]]);
        $this->assertTrue($server->sshManageableBy($operator));
        $this->assertFalse($server->deployableBy($operator));
    }
}
