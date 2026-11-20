<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DefaultTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('c', 32))]);
        Setting::saveCurrent([...Setting::current(), 'proxmox' => ['url' => 'https://pve.example:8006',
            'tokenId' => 'olympra@pve!test', 'tokenSecret' => 'test-secret']]);
        Http::preventStrayRequests();
    }

    private function admin(): User
    {
        return User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin', 'groups' => []]);
    }

    private function resources(array $templates, bool $cloudInit = true): void
    {
        Http::fake(['https://pve.example:8006/api2/json/cluster/resources' => Http::response(['data' => $templates]),
            'https://pve.example:8006/api2/json/cluster/nextid' => Http::response(['data' => '101']),
            'https://pve.example:8006/api2/json/nodes/*/qemu/*/config' => Http::response(['data' => $cloudInit
                ? ['ide2' => 'local-lvm:vm-9001-cloudinit,media=cdrom'] : ['scsi0' => 'local-lvm:vm-9001-disk-0']])]);
    }

    private function template(int $vmid = 9001, string $node = 'pve2'): array
    {
        return ['type' => 'qemu', 'template' => 1, 'vmid' => $vmid, 'node' => $node, 'name' => 'my-own-template'];
    }

    public function test_an_admin_can_select_a_manually_created_template_and_clear_the_default(): void
    {
        $this->resources([$this->template(9000, 'pve1'), $this->template()]);
        $this->actingAs($this->admin())->putJson('/api/proxmox/default-template', ['vmid' => '9001'])->assertOk()
            ->assertJsonPath('defaultTemplate.vmid', 9001)->assertJsonPath('defaultTemplate.node', 'pve2');
        $this->getJson('/api/proxmox/catalog')->assertOk()->assertJsonCount(2, 'templates')
            ->assertJsonPath('defaultTemplate.vmid', 9001)->assertJsonPath('defaultTemplateWarning', null);
        $this->assertSame(9001, Setting::current()['defaultTemplate']['vmid']);
        $this->assertDatabaseHas('audit_events', ['action' => 'proxmox.default-template.updated', 'object' => '9001']);
        $this->putJson('/api/proxmox/default-template', ['vmid' => null])->assertOk()->assertJsonPath('defaultTemplate', null);
        $this->getJson('/api/proxmox/catalog')->assertOk()->assertJsonPath('defaultTemplate', null)->assertJsonPath('defaultTemplateWarning', null);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_only_admins_can_manage_or_read_the_template_catalog(): void
    {
        Http::fake();
        $this->putJson('/api/proxmox/default-template', ['vmid' => 9001])->assertUnauthorized();
        foreach (['operator', 'viewer'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->withoutMiddleware(RefreshIdentity::class)->actingAs($user)
                ->putJson('/api/proxmox/default-template', ['vmid' => null])->assertForbidden();
            $this->getJson('/api/proxmox/catalog')->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_missing_regular_vm_and_lxc_templates_are_rejected_without_changing_the_default(): void
    {
        $this->resources([$this->template(), [...$this->template(9002), 'template' => 0], [...$this->template(9003), 'type' => 'lxc']]);
        $this->actingAs($this->admin())->putJson('/api/proxmox/default-template', ['vmid' => 9001])->assertOk();
        foreach ([9002, 9003, 9999, 'invalid', 1] as $vmid) {
            $this->putJson('/api/proxmox/default-template', ['vmid' => $vmid])->assertUnprocessable();
            $this->assertSame(9001, Setting::current()['defaultTemplate']['vmid']);
        }
    }

    public function test_a_template_without_cloud_init_cannot_be_selected_as_default(): void
    {
        $this->resources([$this->template()], false);
        $this->actingAs($this->admin())->putJson('/api/proxmox/default-template', ['vmid' => 9001])->assertUnprocessable();
        $this->assertNull(Setting::current()['defaultTemplate'] ?? null);
    }

    public function test_a_removed_moved_or_different_cluster_default_is_not_returned_as_active(): void
    {
        $this->resources([$this->template()]);
        $this->actingAs($this->admin());
        foreach ([['vmid' => 9999, 'node' => 'pve2', 'clusterKey' => hash('sha256', 'https://pve.example:8006')],
            ['vmid' => 9001, 'node' => 'pve1', 'clusterKey' => hash('sha256', 'https://pve.example:8006')],
            ['vmid' => 9001, 'node' => 'pve2', 'clusterKey' => hash('sha256', 'https://other.example:8006')]] as $default) {
            Setting::saveCurrent([...Setting::current(), 'defaultTemplate' => $default]);
            $response = $this->getJson('/api/proxmox/catalog')->assertOk()->assertJsonPath('defaultTemplate', null);
            $this->assertNotEmpty($response->json('defaultTemplateWarning'));
        }
    }

    public function test_saving_settings_preserves_the_default_until_the_proxmox_url_changes(): void
    {
        $this->resources([$this->template()]);
        $this->actingAs($this->admin())->putJson('/api/proxmox/default-template', ['vmid' => 9001])->assertOk();
        $data = Setting::current();
        $data['name'] = 'Renamed Olympra';
        $data['defaultTemplate'] = ['vmid' => 9999];
        $this->postJson('/api/settings', $data)->assertOk();
        $this->assertSame(9001, Setting::current()['defaultTemplate']['vmid']);
        $data['proxmox']['url'] = 'https://other.example:8006';
        $this->postJson('/api/settings', $data)->assertOk();
        $this->assertNull(Setting::current()['defaultTemplate']);
    }

    public function test_proxmox_failure_keeps_the_saved_default(): void
    {
        $saved = ['vmid' => 9001, 'node' => 'pve2', 'clusterKey' => hash('sha256', 'https://pve.example:8006')];
        Setting::saveCurrent([...Setting::current(), 'defaultTemplate' => $saved]);
        Http::fake(['https://pve.example:8006/api2/json/cluster/resources' => Http::response([], 503)]);
        $this->actingAs($this->admin())->putJson('/api/proxmox/default-template', ['vmid' => 9002])->assertStatus(502);
        $this->assertSame($saved, Setting::current()['defaultTemplate']);
    }

    public function test_changing_the_proxmox_connection_during_validation_does_not_store_a_foreign_default(): void
    {
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/cluster/resources')) {
                return Http::response(['data' => [$this->template()]]);
            }
            Setting::saveCurrent([...Setting::current(), 'proxmox' => [...Setting::current()['proxmox'], 'url' => 'https://other.example:8006']]);

            return Http::response(['data' => ['ide2' => 'local-lvm:vm-9001-cloudinit,media=cdrom']]);
        });
        $this->actingAs($this->admin())->putJson('/api/proxmox/default-template', ['vmid' => 9001])->assertConflict();
        $this->assertNull(Setting::current()['defaultTemplate'] ?? null);
    }
}
