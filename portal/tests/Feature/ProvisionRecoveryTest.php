<?php

namespace Tests\Feature;

use App\Jobs\ProvisionVm;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\AnsibleRunner;
use App\Services\GuestBootstrap;
use App\Services\Identity;
use App\Services\Proxmox;
use App\Services\Target;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProvisionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private bool $changed = false;

    private string $status = 'running';

    private string $bootstrapStatus = 'exit:0';

    private function fixture(): VmProvision
    {
        $actor = User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin']);
        $this->actingAs($actor);
        Setting::saveCurrent([...Setting::current(), 'proxmox' => ['url' => 'https://pve.example.test:8006', 'tokenId' => 'test@pve!hub', 'tokenSecret' => 'fixture']]);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $data = match (true) {
                str_ends_with($path, '/cluster/resources') => [['type' => 'qemu', 'vmid' => 102, 'name' => 'test-vm', 'node' => 'pve1', 'status' => $this->status]],
                str_ends_with($path, '/config') => ['ciuser' => 'olympra-bootstrap', 'smbios1' => 'uuid=fixture', 'net0' => 'virtio=AA:BB:CC:DD:EE:FF,bridge=vmbr0'],
                str_ends_with($path, '/agent/file-read') && str_starts_with($request['file'], '/run/olympra-bootstrap/') => ['content' => $this->bootstrapStatus],
                str_ends_with($path, '/agent/file-read') => ['content' => 'ssh-ed25519 '.($this->changed ? 'CHANGED' : 'AAAA').' host'],
                str_ends_with($path, '/agent/exec') => ['pid' => 123],
                str_ends_with($path, '/agent/exec-status') => ['exited' => true, 'exitcode' => 0],
                str_ends_with($path, '/agent/network-get-interfaces') => ['result' => [['hardware-address' => 'AA:BB:CC:DD:EE:FF', 'ip-addresses' => [['ip-address-type' => 'ipv4', 'ip-address' => '10.20.30.40']]]]],
                str_ends_with($path, '/agent/ping') => [],
                default => throw new \RuntimeException('Unexpected Proxmox request: '.$path),
            };

            return Http::response(['data' => $data]);
        });

        return VmProvision::create(['user_id' => $actor->id, 'cluster_key' => hash('sha256', 'https://pve.example.test:8006'), 'vmid' => 102, 'state' => 'failed', 'stage' => 'bootstrapping', 'plan' => ['node' => 'pve1', 'name' => 'test-vm', 'sshUsers' => [], 'sshAccounts' => [], 'groups' => ['team'], 'subjects' => [], 'applySoftware' => false]]);
    }

    public function test_explicit_recovery_registers_existing_vm_without_clone_start_or_config_writes(): void
    {
        $row = $this->fixture();
        $this->postJson('/api/proxmox/provisions/'.$row->id.'/recover', ['confirm' => true])->assertAccepted();
        $this->postJson('/api/proxmox/provisions/'.$row->id.'/recover', ['confirm' => true])->assertConflict();
        Queue::assertPushed(ProvisionVm::class, 1);
        $bootstrap = $this->mock(GuestBootstrap::class);
        $bootstrap->shouldReceive('script')->once()->with([])->andReturn('bounded-bootstrap');
        $bootstrap->shouldReceive('trustHost')->once()->with('10.20.30.40', 'ssh-ed25519 AAAA host');
        $this->mock(AnsibleRunner::class)->shouldReceive('run')->once()->andReturn(['ok' => 2, 'changed' => 1]);
        $target = $this->mock(Target::class);
        $target->shouldReceive('run')->once()->andReturn(['containers' => [], 'packages' => [], 'services' => []]);
        (new ProvisionVm($row->id))->handle($bootstrap, app(Identity::class), $target);
        $this->assertSame('succeeded', $row->fresh()->state);
        $this->assertNotNull($row->fresh()->server_id);
        $this->assertSame('10.20.30.40', ManagedServer::findOrFail($row->fresh()->server_id)->host);
        Http::assertNotSent(fn ($r) => in_array($r->method(), ['PUT', 'DELETE']) || str_ends_with($r->url(), '/clone') || str_ends_with($r->url(), '/status/start'));
        $this->getJson('/api/proxmox/inventory')->assertOk()->assertJsonPath('guests.0.serverId', $row->fresh()->server_id);
        $this->getJson('/api/servers/'.$row->fresh()->server_id.'/resources')->assertOk()->assertJsonPath('vmid', 102)->assertJsonPath('status', 'running');
        $this->actingAs(User::factory()->create(['subject' => 'local:other', 'role' => 'viewer', 'groups' => []]));
        $this->getJson('/api/servers/'.$row->fresh()->server_id.'/resources')->assertNotFound();
    }

    public function test_unavailable_bootstrap_status_is_bounded_and_never_resubmits_the_script(): void
    {
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake([
            '*/agent/exec' => Http::response(['data' => ['pid' => 42]]),
            '*/agent/file-read?*' => Http::response(['message' => 'sensitive internal details'], 500),
        ]);
        $api = new Proxmox(['url' => 'https://pve.example.test', 'tokenId' => 'fixture', 'tokenSecret' => 'fixture']);
        try {
            $api->bootstrapGuest('/nodes/pve1/qemu/102', 'exit 0');
            $this->fail('Missing bootstrap result was accepted.');
        } catch (HttpException $error) {
            $this->assertSame(504, $error->getStatusCode());
            $this->assertStringNotContainsString('sensitive', $error->getMessage());
        }
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
        Http::assertSentCount(21);
    }

    public function test_failed_package_configuration_stops_recovery_before_registration(): void
    {
        $row = $this->fixture();
        $this->bootstrapStatus = 'exit:100';
        $this->postJson('/api/proxmox/provisions/'.$row->id.'/recover', ['confirm' => true])->assertAccepted();
        $bootstrap = $this->mock(GuestBootstrap::class);
        $bootstrap->shouldReceive('script')->once()->andReturn('exit 100');
        $bootstrap->shouldNotReceive('trustHost');
        (new ProvisionVm($row->id))->handle($bootstrap, app(Identity::class), app(Target::class));
        $row->refresh();
        $this->assertSame('failed', $row->state);
        $this->assertStringContainsString('exitcode 100', $row->result['error']);
        $this->assertDatabaseCount('managed_servers', 0);
    }

    public function test_changed_host_identity_blocks_worker_before_guest_writes(): void
    {
        $row = $this->fixture();
        $this->postJson('/api/proxmox/provisions/'.$row->id.'/recover', ['confirm' => true])->assertAccepted();
        $this->changed = true;
        $bootstrap = $this->mock(GuestBootstrap::class);
        $bootstrap->shouldNotReceive('script');
        $target = $this->mock(Target::class);
        $target->shouldNotReceive('run');
        (new ProvisionVm($row->id))->handle($bootstrap, app(Identity::class), $target);
        $this->assertSame('failed', $row->fresh()->state);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/agent/exec'));
        $this->assertDatabaseCount('managed_servers', 0);
    }

    public function test_recovery_requires_admin_confirmation_original_cluster_and_late_failure(): void
    {
        $row = $this->fixture();
        $path = '/api/proxmox/provisions/'.$row->id.'/recover';
        $this->postJson($path)->assertUnprocessable();
        $row->update(['stage' => 'cloning']);
        $this->postJson($path, ['confirm' => true])->assertConflict();
        $row->update(['stage' => 'bootstrapping', 'cluster_key' => str_repeat('b', 64)]);
        $this->postJson($path, ['confirm' => true])->assertConflict();
        $this->actingAs(User::factory()->create(['subject' => 'local:viewer', 'role' => 'viewer']));
        $this->postJson($path, ['confirm' => true])->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_stopped_vm_and_legacy_manual_accounts_are_not_modified(): void
    {
        $row = $this->fixture();
        $this->status = 'stopped';
        $this->postJson('/api/proxmox/provisions/'.$row->id.'/recover', ['confirm' => true])->assertConflict();
        $this->status = 'running';
        $row->update(['plan' => [...$row->plan, 'sshUsers' => [['name' => 'legacy']]]]);
        $this->postJson('/api/proxmox/provisions/'.$row->id.'/recover', ['confirm' => true])->assertUnprocessable();
        Queue::assertNothingPushed();
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/agent/exec'));
    }
}
