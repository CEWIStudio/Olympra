<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Jobs\ProvisionVm;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\GuestBootstrap;
use App\Services\Identity;
use App\Services\Target;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProxmoxNodeOptionsTest extends TestCase
{
    use RefreshDatabase;

    private function environment(): void
    {
        Setting::saveCurrent([...Setting::current(), 'proxmox' => ['url' => 'https://pve.test:8006', 'tokenId' => 'admin@pve!Hub', 'tokenSecret' => 'secret']]);
        $this->actingAs(User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin']));
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/cluster/resources')) {
                return Http::response(['data' => [['type' => 'node', 'node' => 'pve1'], ['type' => 'qemu', 'template' => 1, 'vmid' => 9000, 'node' => 'pve1']]]);
            }
            if (str_ends_with($request->url(), '/cluster/nextid')) {
                return Http::response(['data' => 101]);
            }
            if (str_ends_with($request->url(), '/9000/config')) {
                return Http::response(['data' => ['scsi0' => 'fast:vm-9000-disk-0,size=10G', 'ide2' => 'fast:cloudinit']]);
            }
            if (str_ends_with($request->url(), '/storage')) {
                return Http::response(['data' => [['storage' => 'fast', 'type' => 'lvmthin', 'active' => 1, 'enabled' => 1, 'content' => 'images,rootdir', 'avail' => 107374182400], ['storage' => 'backup', 'active' => 1, 'enabled' => 1, 'content' => 'backup'], ['storage' => 'offline', 'active' => 0, 'content' => 'images'], ['storage' => 'disabled', 'active' => 1, 'enabled' => 0, 'content' => 'images']]]);
            }
            if (str_ends_with($request->url(), '/network')) {
                return Http::response(['data' => [['iface' => 'vmbr0', 'type' => 'bridge', 'active' => 1, 'bridge_vlan_aware' => 1], ['iface' => 'ovs0', 'type' => 'OVSBridge', 'active' => 1], ['iface' => 'eth0', 'type' => 'eth', 'active' => 1], ['iface' => 'vmbr9', 'type' => 'bridge', 'active' => 0]]]);
            }

            return Http::response([], 404);
        });
    }

    public function test_only_admins_can_fetch_node_options(): void
    {
        $this->getJson('/api/proxmox/node-options?node=pve1')->assertUnauthorized();
        $this->withoutMiddleware(RefreshIdentity::class)->actingAs(User::factory()->create(['subject' => 'authentik:operator', 'role' => 'operator']));
        $this->getJson('/api/proxmox/node-options?node=pve1')->assertForbidden();
    }

    public function test_only_active_image_storage_and_bridges_on_the_selected_node_are_returned(): void
    {
        $this->environment();
        $this->getJson('/api/proxmox/node-options?node=pve1')->assertOk()->assertJsonCount(1, 'storages')->assertJsonPath('storages.0.storage', 'fast')->assertJsonPath('storages.0.available', 107374182400)->assertJsonCount(2, 'bridges')->assertJsonPath('bridges.0.bridge', 'vmbr0')->assertJsonPath('bridges.0.vlanAware', true)->assertDontSee('secret');
        $this->getJson('/api/proxmox/node-options?node=unknown')->assertUnprocessable();
        $this->getJson('/api/proxmox/node-options?node=../bad')->assertUnprocessable();
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_unavailable_storage_and_bridge_are_rejected_before_queuing(): void
    {
        $this->environment();
        Queue::fake();
        $this->mock(GuestBootstrap::class)->shouldReceive('script')->andReturn('fixture');
        $plan = ['name' => 'test-vm', 'vmid' => 101, 'template' => 9000, 'node' => 'pve1', 'storage' => 'fast', 'bridge' => 'vmbr0', 'cores' => 2, 'memory' => 2048, 'groups' => [], 'subjects' => [], 'sshUsers' => []];
        $this->postJson('/api/proxmox/provisions', [...$plan, 'storage' => 'backup'])->assertUnprocessable();
        $this->postJson('/api/proxmox/provisions', [...$plan, 'bridge' => 'eth0'])->assertUnprocessable();
        $this->assertDatabaseCount('vm_provisions', 0);
        Queue::assertNothingPushed();
    }

    public function test_catalog_skips_ids_reserved_by_previous_requests(): void
    {
        $this->environment();
        VmProvision::create(['user_id' => auth()->id(), 'cluster_key' => hash('sha256', 'https://pve.test:8006'), 'vmid' => 101, 'plan' => ['kind' => 'template', 'name' => 'old'], 'state' => 'failed', 'stage' => 'checking']);
        $this->getJson('/api/proxmox/catalog')->assertOk()->assertJsonPath('nextId', 102)->assertJsonMissingPath('imageProfiles');
    }

    public function test_storage_is_rechecked_before_the_worker_clones(): void
    {
        $this->environment();
        Queue::fake();
        $bootstrap = $this->mock(GuestBootstrap::class);
        $bootstrap->shouldReceive('script')->andReturn('fixture');
        $bootstrap->shouldReceive('publicKey')->andReturn('ssh-ed25519 AAAATEST fixture');
        $plan = ['name' => 'test-vm', 'vmid' => 101, 'template' => 9000, 'node' => 'pve1', 'storage' => 'fast', 'bridge' => 'vmbr0', 'cores' => 2, 'memory' => 2048, 'groups' => [], 'subjects' => [], 'sshUsers' => []];
        $id = $this->postJson('/api/proxmox/provisions', $plan)->assertAccepted()->json('id');
        Http::swap(new Factory);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/cluster/resources')) {
                return Http::response(['data' => [['type' => 'qemu', 'vmid' => 9000, 'template' => 1, 'node' => 'pve1']]]);
            }
            if (str_ends_with($request->url(), '/config')) {
                return Http::response(['data' => ['ide2' => 'fast:cloudinit']]);
            }

            return Http::response(['data' => []]);
        });
        $target = $this->mock(Target::class);
        $target->shouldNotReceive('run');
        (new ProvisionVm($id))->handle($bootstrap, app(Identity::class), $target);
        $row = VmProvision::findOrFail($id);
        $this->assertSame('failed', $row->state);
        $this->assertStringContainsString('doelopslag', $row->result['error']);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }
}
