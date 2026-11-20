<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProxmoxInventoryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): void
    {
        Setting::saveCurrent([...Setting::current(), 'proxmox' => ['url' => 'https://pve.example.test:8006', 'tokenId' => 'admin@pve!Hub', 'tokenSecret' => 'private-secret']]);
        $this->actingAs(User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin']));
    }

    public function test_cluster_discovery_is_administrator_only(): void
    {
        Http::fake();
        $this->getJson('/api/proxmox/inventory')->assertUnauthorized();
        foreach (['viewer', 'operator'] as $role) {
            $this->withoutMiddleware(RefreshIdentity::class)->actingAs(User::factory()->create(['subject' => 'authentik:'.$role, 'role' => $role]));
            $this->getJson('/api/proxmox/inventory')->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_existing_guests_are_listed_read_only_without_importing_or_exposing_unneeded_fields(): void
    {
        $this->admin();
        Http::fake(['*' => Http::response(['data' => [
            ['type' => 'node', 'node' => 'pve1', 'status' => 'online'],
            ['type' => 'qemu', 'vmid' => 200, 'name' => 'Existing VM', 'node' => 'pve1', 'status' => 'running', 'cpu' => 0.1, 'maxcpu' => 4, 'mem' => 1024 ** 3, 'maxmem' => 4 * 1024 ** 3, 'privateNote' => 'do-not-expose'],
            ['type' => 'qemu', 'vmid' => 201, 'name' => 'Stopped VM', 'node' => 'pve1', 'status' => 'stopped', 'template' => 0],
            ['type' => 'lxc', 'vmid' => 202, 'name' => 'Container', 'node' => 'pve1', 'status' => 'running'],
            ['type' => 'qemu', 'vmid' => 9000, 'name' => 'Template', 'template' => 1],
            ['type' => 'storage', 'storage' => 'backup'],
        ]])]);
        $this->getJson('/api/proxmox/inventory')->assertOk()->assertJsonPath('configured', true)->assertJsonCount(3, 'guests')->assertJsonCount(1, 'nodes')
            ->assertJsonPath('counts.vms', 2)->assertJsonPath('counts.containers', 1)->assertJsonPath('counts.running', 2)->assertJsonPath('counts.stopped', 1)->assertJsonPath('counts.templates', 1)
            ->assertJsonPath('guests.0.vmid', 200)->assertJsonPath('guests.0.maxMemory', 4 * 1024 ** 3)->assertJsonPath('guests.1.status', 'stopped')->assertDontSee('do-not-expose')->assertDontSee('private-secret');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/api2/json/cluster/resources'));
        $this->assertSame(0, ManagedServer::count());
    }

    public function test_unconfigured_inventory_is_not_reported_as_an_empty_cluster(): void
    {
        $this->admin();
        Setting::saveCurrent([...Setting::current(), 'proxmox' => []]);
        Http::fake();
        $this->getJson('/api/proxmox/inventory')->assertOk()->assertJsonPath('configured', false)->assertJsonPath('counts', null);
        Http::assertNothingSent();
    }

    public function test_unreachable_inventory_returns_an_error_instead_of_zero_guests(): void
    {
        $this->admin();
        Http::fake(['*' => Http::response([], 403)]);
        $this->getJson('/api/proxmox/inventory')->assertStatus(502)->assertSee('HTTP 403');
    }
}
