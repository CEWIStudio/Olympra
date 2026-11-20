<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Jobs\RunInfrastructure;
use App\Jobs\RunManagement;
use App\Models\InfrastructureRun;
use App\Models\KumaMonitor;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\AnsibleRunner;
use App\Services\Identity;
use App\Services\OpenTofuRunner;
use App\Services\VmManagementTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServerRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RefreshIdentity::class);
        Queue::fake();
        Http::preventStrayRequests();
        Setting::saveCurrent(Setting::current());
    }

    private function environment(): array
    {
        $people = [];
        foreach (['super' => 'admin', 'manager' => 'operator', 'reader' => 'viewer', 'foreign' => 'operator'] as $name => $role) {
            $people[$name] = User::factory()->create(['name' => $name, 'subject' => 'local:'.Str::uuid(), 'role' => $role, 'groups' => $name === 'manager' ? ['team-a'] : [],
                'local_login_enabled' => true, 'managed_locally' => true]);
        }
        $servers = [];
        foreach (['a', 'b'] as $letter) {
            $server = ManagedServer::create(['name' => 'server-'.$letter, 'host' => $letter === 'a' ? '192.0.2.10' : '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps',
                'groups' => ['team-'.$letter], 'subjects' => $letter === 'a' ? [$people['reader']->subject] : [$people['foreign']->subject], 'ansible_ready' => true, 'ssh_access' => []]);
            VmProvision::create(['server_id' => $server->id, 'user_id' => $people['super']->id, 'vmid' => $letter === 'a' ? 101 : 102,
                'cluster_key' => str_repeat('a', 64), 'state' => 'succeeded', 'stage' => 'ready',
                'plan' => ['name' => $server->name, 'node' => 'pve1', 'engine' => 'opentofu', 'infrastructure' => ['cores' => 2, 'memory' => 2048, 'diskGiB' => 20, 'started' => true, 'node' => 'pve1', 'vmid' => 101]]]);
            $servers[$letter] = $server;
        }

        return [$people, $servers];
    }

    public function test_three_roles_only_see_assigned_servers_and_readers_cannot_change_them(): void
    {
        [$people, $servers] = $this->environment();
        $this->actingAs($people['super'])->getJson('/api/servers')->assertJsonCount(2);
        foreach (['manager', 'reader'] as $name) {
            $this->actingAs($people[$name])->getJson('/api/servers')->assertJsonCount(1)->assertJsonPath('0.id', $servers['a']->id);
            $this->getJson('/api/servers/'.$servers['b']->id)->assertNotFound();
            $this->getJson('/api/servers/'.$servers['b']->id.'/resources')->assertNotFound();
            foreach (['management', 'infrastructure', 'ssh-access', 'ssh-candidates'] as $endpoint) {
                $this->getJson('/api/servers/'.$servers['b']->id.'/'.$endpoint)->assertForbidden();
            }
        }
        $this->actingAs($people['reader'])->getJson('/api/servers/'.$servers['a']->id)->assertOk()->assertJsonPath('deploy', false);
        foreach (['management', 'infrastructure', 'ssh-access', 'ssh-candidates'] as $endpoint) {
            $this->getJson('/api/servers/'.$servers['a']->id.'/'.$endpoint)->assertForbidden();
        }
        foreach (['refresh' => [], 'management' => ['action' => 'update'], 'infrastructure/plan' => ['cores' => 4, 'memory' => 4096, 'diskGiB' => 20, 'started' => true]] as $endpoint => $body) {
            $this->postJson('/api/servers/'.$servers['a']->id.'/'.$endpoint, $body)->assertForbidden();
        }
        $this->putJson('/api/servers/'.$servers['a']->id.'/ssh-access', ['grants' => []])->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_scoped_administrator_can_manage_assigned_server_but_cannot_administer_the_hub_or_reassign_access(): void
    {
        [$people, $servers] = $this->environment();
        $this->actingAs($people['manager']);
        foreach (['management', 'infrastructure', 'ssh-access', 'ssh-candidates'] as $endpoint) {
            $this->getJson('/api/servers/'.$servers['a']->id.'/'.$endpoint)->assertOk();
        }
        $this->postJson('/api/servers/'.$servers['a']->id.'/management', ['action' => 'software', 'component' => 'packages', 'packages' => ['curl']])->assertAccepted();
        Queue::assertPushed(RunManagement::class);
        foreach (['settings', 'users', 'groups', 'audit', 'proxmox/inventory', 'proxmox/catalog', 'proxmox/provisions', 'ansible/settings', 'zabbix/settings', 'monitoring/settings', 'inventory/settings'] as $endpoint) {
            $this->getJson('/api/'.$endpoint)->assertForbidden();
        }
        foreach (['settings', 'users', 'groups', 'proxmox/provisions', 'ansible/settings', 'zabbix/settings', 'monitoring/settings'] as $endpoint) {
            $this->postJson('/api/'.$endpoint, [])->assertForbidden();
        }
        $this->putJson('/api/users/'.$people['manager']->id, ['role' => 'admin', 'serverIds' => [$servers['b']->id]])->assertForbidden();
        $this->putJson('/api/servers/'.$servers['a']->id, ['subjects' => [$people['foreign']->subject]])->assertForbidden();
        $this->postJson('/api/servers/'.$servers['b']->id.'/management', ['action' => 'update'])->assertForbidden();
        $this->postJson('/api/servers/'.$servers['b']->id.'/infrastructure/plan', [])->assertForbidden();
    }

    public function test_super_user_can_assign_and_revoke_direct_server_access_without_changing_other_assignments(): void
    {
        [$people, $servers] = $this->environment();
        $reader = $people['reader'];
        $body = ['name' => $reader->name, 'email' => $reader->email, 'role' => 'viewer', 'active' => true, 'localLogin' => true, 'groups' => [], 'serverIds' => [$servers['b']->id]];
        $this->actingAs($people['super'])->putJson('/api/users/'.$reader->id, $body)->assertOk()->assertJsonPath('serverIds.0', $servers['b']->id);
        $this->assertNotContains($reader->subject, $servers['a']->fresh()->subjects);
        $this->assertContains($people['foreign']->subject, $servers['b']->fresh()->subjects);
        $this->actingAs($reader->fresh())->getJson('/api/servers')->assertJsonCount(1)->assertJsonPath('0.id', $servers['b']->id);
        $this->getJson('/api/servers/'.$servers['a']->id)->assertNotFound();
        $this->actingAs($people['super'])->putJson('/api/users/'.$reader->id, [...$body, 'serverIds' => [(string) Str::uuid()]])->assertUnprocessable();
    }

    public function test_scoped_ssh_acl_can_only_grant_assigned_users_and_never_exposes_other_accounts(): void
    {
        [$people, $servers] = $this->environment();
        foreach (['reader', 'foreign'] as $name) {
            $people[$name]->forceFill(['ssh_username' => $name, 'ssh_public_key' => 'ssh-ed25519 AAAATEST '.$name])->save();
        }
        $this->actingAs($people['manager'])->getJson('/api/servers/'.$servers['a']->id.'/ssh-candidates')->assertJsonCount(1)->assertJsonPath('0.name', 'reader')->assertDontSee('foreign');
        $this->putJson('/api/servers/'.$servers['a']->id.'/ssh-access', ['grants' => [['userId' => $people['foreign']->id, 'sudo' => true]]])->assertUnprocessable();
        $this->putJson('/api/servers/'.$servers['a']->id.'/ssh-access', ['grants' => [['userId' => $people['reader']->id, 'sudo' => false]]])->assertUnprocessable();
        $this->putJson('/api/servers/'.$servers['a']->id.'/ssh-access', [])->assertAccepted();
        $this->assertSame([], $servers['a']->fresh()->ssh_access);
        $this->actingAs($people['reader'])->putJson('/api/servers/'.$servers['a']->id.'/ssh-access', ['grants' => []])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_queued_ansible_and_opentofu_actions_recheck_server_assignment_after_revocation(): void
    {
        [$people, $servers] = $this->environment();
        $manager = $people['manager'];
        $server = $servers['a'];
        $this->actingAs($manager)->postJson('/api/servers/'.$server->id.'/management', ['action' => 'update'])->assertAccepted();
        $management = ManagementRun::firstOrFail();
        $runner = $this->partialMock(OpenTofuRunner::class);
        $runner->shouldReceive('assertOwnership')->times(3);
        $runId = $this->postJson('/api/servers/'.$server->id.'/infrastructure/plan', ['cores' => 4, 'memory' => 4096, 'diskGiB' => 30, 'started' => true])->assertConflict();
        $management->update(['state' => 'succeeded']);
        $runId = $this->postJson('/api/servers/'.$server->id.'/infrastructure/plan', ['cores' => 4, 'memory' => 4096, 'diskGiB' => 30, 'started' => true])->assertAccepted()->json('id');
        $runner->shouldReceive('plan')->once()->andReturn(['summary' => ['action' => 'update', 'changes' => []], 'hash' => str_repeat('a', 64)]);
        (new RunInfrastructure($runId, false))->handle($runner, app(Identity::class));
        $this->postJson('/api/servers/'.$server->id.'/infrastructure/'.$runId.'/apply', ['confirm' => true])->assertAccepted();
        $server->update(['groups' => []]);
        $runner->shouldNotReceive('apply');
        (new RunInfrastructure($runId, true))->handle($runner, app(Identity::class));
        $this->assertSame('failed', InfrastructureRun::find($runId)->state);
        $management->update(['state' => 'queued']);
        $ansible = $this->mock(AnsibleRunner::class);
        $ansible->shouldNotReceive('run');
        $target = $this->mock(VmManagementTarget::class);
        $target->shouldNotReceive('inspect');
        (new RunManagement($management->id))->handle($ansible, $target);
        $this->assertSame('failed', $management->fresh()->state);
        Http::assertNothingSent();
    }

    public function test_server_bound_monitor_cannot_bypass_server_assignment_through_monitor_groups(): void
    {
        [$people, $servers] = $this->environment();
        $monitor = new KumaMonitor(['server_id' => $servers['b']->id, 'groups' => ['team-a']]);
        $this->assertFalse($monitor->visibleTo($people['manager'], [$servers['a']->id]));
        $this->assertTrue($monitor->visibleTo($people['super'], []));
        $people['manager']->is_active = false;
        $this->assertFalse($servers['a']->manageableBy($people['manager']));

    }
}
