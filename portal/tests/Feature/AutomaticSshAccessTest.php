<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Jobs\ReconcileSshAccess;
use App\Jobs\RunManagement;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\AnsibleRunner;
use App\Services\AutomaticSshAccess;
use App\Services\PersonalSshKeys;
use App\Services\PlaybookSource;
use App\Services\VmManagementTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AutomaticSshAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withoutMiddleware(RefreshIdentity::class);
        Setting::saveCurrent(Setting::current());
    }

    private function person(string $name, string $role = 'operator', array $groups = []): User
    {
        $user = User::factory()->create(['name' => $name, 'subject' => 'local:'.Str::uuid(), 'role' => $role, 'groups' => $groups, 'local_login_enabled' => true, 'managed_locally' => true]);
        app(PersonalSshKeys::class)->assignUsername($user, null);
        $user->forceFill(['ssh_public_key' => 'ssh-ed25519 AAAATEST '.$user->ssh_username])->save();

        return $user;
    }

    private function server(User $owner): ManagedServer
    {
        $server = ManagedServer::create(['name' => 'test-vm', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'ansible_ready' => true, 'groups' => ['team-a'], 'subjects' => []]);
        VmProvision::create(['user_id' => $owner->id, 'server_id' => $server->id, 'vmid' => 101, 'cluster_key' => str_repeat('a', 64), 'state' => 'succeeded', 'stage' => 'ready', 'plan' => ['name' => 'test-vm', 'node' => 'pve1']]);

        return $server;
    }

    public function test_short_names_ignore_prefixes_and_are_permanently_reserved_without_renaming_existing_accounts(): void
    {
        $keys = app(PersonalSshKeys::class);
        $christian = $this->person('Christian Winkel');
        $dylan = $this->person('Dylan Franssen');
        $tom = $this->person('Tom van der Meer');
        $this->assertSame('cwi', $christian->ssh_username);
        $this->assertSame('dfr', $dylan->ssh_username);
        $this->assertSame('tme', $tom->ssh_username);
        $second = $this->person('Chris Winters');
        $this->assertSame('cwi2', $second->ssh_username);
        $keys->assignUsername($christian, 'cwinkel');
        $third = $this->person('Christian Winkel');
        $this->assertSame('cwi3', $third->ssh_username);
        $third->update(['name' => 'Andere Achternaam']);
        $keys->assignUsername($third, null);
        $this->assertSame('cwi3', $third->fresh()->ssh_username);
        $this->assertDatabaseHas('ssh_account_names', ['name' => 'cwi', 'user_id' => $christian->id]);
        $reserved = $this->person('Sys');
        $this->assertSame('sys2', $reserved->ssh_username);
    }

    public function test_only_super_users_and_assigned_administrators_receive_ssh_and_sudo(): void
    {
        $super = $this->person('Super Person', 'admin');
        $manager = $this->person('Christian Winkel', 'operator', ['team-a']);
        $reader = $this->person('Dylan Franssen', 'viewer', ['team-a']);
        $foreign = $this->person('Foreign Person');
        $server = $this->server($super);
        $policy = app(AutomaticSshAccess::class);
        $this->assertSame([['userId' => $super->id, 'sudo' => true], ['userId' => $manager->id, 'sudo' => true]], $policy->grants($server));
        $this->assertTrue($policy->synchronize($server));
        $this->assertFalse($policy->synchronize($server));
        $this->assertDatabaseCount('management_runs', 1);
        $run = ManagementRun::firstOrFail();
        $this->assertTrue($run->system_access);
        $this->assertNull($run->user_id);
        $this->assertSame('access', $run->action);
        Queue::assertPushed(RunManagement::class, 1);
        $manager->update(['role' => 'viewer']);
        $this->assertTrue($policy->synchronize($server));
        $this->assertSame([['userId' => $super->id, 'sudo' => true]], $server->fresh()->ssh_access);
        $super->update(['is_active' => false]);
        $this->assertTrue($policy->synchronize($server));
        $this->assertSame([], $server->fresh()->ssh_access);
    }

    public function test_system_job_applies_current_policy_even_without_an_active_super_user_and_cannot_be_forged_for_software(): void
    {
        $owner = $this->person('Disabled Owner', 'admin');
        $server = $this->server($owner);
        $owner->update(['is_active' => false]);
        app(AutomaticSshAccess::class)->synchronize($server);
        $run = ManagementRun::firstOrFail();
        $target = $this->mock(VmManagementTarget::class);
        $target->shouldReceive('inspect')->once();
        $runner = $this->mock(AnsibleRunner::class);
        $runner->shouldReceive('run')->once()->withArgs(fn ($vm, $action) => $vm->id === $server->id && $action === 'access')->andReturn(['ok' => 2, 'changed' => 1]);
        (new RunManagement($run->id))->handle($runner, $target);
        $this->assertSame('succeeded', $run->fresh()->state);
        $this->assertSame('applied', $server->fresh()->ssh_sync_state);
        $bad = ManagementRun::create(['server_id' => $server->id, 'user_id' => null, 'system_access' => true, 'action' => 'software', 'state' => 'queued', 'plan' => []]);
        (new RunManagement($bad->id))->handle($runner, $target);
        $this->assertSame('failed', $bad->fresh()->state);
    }

    public function test_policy_change_after_queue_supersedes_old_grants_and_rotation_reconciles_without_changing_assignments(): void
    {
        $super = $this->person('Super Person', 'admin');
        $manager = $this->person('Christian Winkel', 'operator', ['team-a']);
        $server = $this->server($super);
        $policy = app(AutomaticSshAccess::class);
        $policy->synchronize($server);
        $run = ManagementRun::firstOrFail();
        $server->update(['groups' => []]);
        $runner = $this->mock(AnsibleRunner::class);
        $runner->shouldNotReceive('run');
        $target = $this->mock(VmManagementTarget::class);
        $target->shouldNotReceive('inspect');
        (new RunManagement($run->id))->handle($runner, $target);
        $this->assertSame('superseded', $run->fresh()->state);
        Queue::assertPushed(ReconcileSshAccess::class);
        $this->assertTrue($policy->synchronize($server));
        $latest = ManagementRun::latest()->orderByDesc('id')->first();
        $latest->update(['state' => 'succeeded']);
        $super->forceFill(['ssh_public_key' => 'ssh-ed25519 AAAANEW rotated'])->save();
        $this->assertTrue($policy->synchronize($server));
        $this->assertSame([['userId' => $super->id, 'sudo' => true]], $server->fresh()->ssh_access);
    }

    public function test_user_creation_reserves_short_name_and_server_assignment_enqueues_policy_without_exposing_private_keys(): void
    {
        $super = $this->person('Super Person', 'admin');
        $server = $this->server($super);
        $response = $this->actingAs($super)->postJson('/api/users', ['name' => 'Tom van der Meer', 'email' => 'tom@example.test', 'role' => 'operator', 'active' => true, 'localLogin' => true, 'password' => 'Test-password-long-enough-123!', 'groups' => [], 'serverIds' => [$server->id], 'generateSsh' => false])->assertCreated()->assertJsonPath('ssh.username', 'tme');
        Queue::assertPushed(ReconcileSshAccess::class);
        $this->assertStringNotContainsString('PRIVATE KEY', $response->getContent());
        $tom = User::findOrFail($response->json('id'));
        $this->assertTrue($server->fresh()->manageableBy($tom));
        $this->actingAs($tom)->putJson('/api/servers/'.$server->id.'/ssh-access', ['grants' => []])->assertUnprocessable();
        $this->actingAs($super)->getJson('/api/servers/'.$server->id.'/ssh-access')->assertOk()->assertJsonPath('automatic', true);
    }

    public function test_scheduler_and_failed_playbook_source_preserve_failed_state_without_fallback(): void
    {
        $super = $this->person('Super Person', 'admin');
        $server = $this->server($super);
        $config = PlaybookSource::defaults();
        $config['source'] = 'gitlab';
        Setting::saveCurrent([...Setting::current(), 'ansible' => $config]);
        $policy = app(AutomaticSshAccess::class);
        $this->assertTrue($policy->synchronize($server));
        $this->assertSame('failed', $server->fresh()->ssh_sync_state);
        $this->assertSame('gitlab', ManagementRun::first()->plan['source']['source']);
        $this->assertFalse($policy->synchronize($server));
        Queue::assertNotPushed(RunManagement::class);
        $this->artisan('olympra:ssh-reconcile')->assertSuccessful();
        Queue::assertPushed(ReconcileSshAccess::class);
    }

    public function test_system_ssh_history_prevents_lossy_rollback(): void
    {
        $super = $this->person('Super Person', 'admin');
        $server = $this->server($super);
        app(AutomaticSshAccess::class)->synchronize($server);
        $migration = require database_path('migrations/2026_11_18_144135_add_system_ssh_policy_to_management_runs.php');
        try {
            $migration->down();
            $this->fail('System history removed');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('back-up', $exception->getMessage());
        }
        $this->assertDatabaseHas('management_runs', ['user_id' => null, 'system_access' => true]);
    }

    public function test_actual_ansible_variables_ignore_obsolete_manual_grants(): void
    {
        $super = $this->person('Super Person', 'admin');
        $reader = $this->person('Dylan Franssen', 'viewer', ['team-a']);
        $server = $this->server($super);
        $server->update(['ssh_access' => [['userId' => $reader->id, 'sudo' => true]]]);
        $directory = sys_get_temp_dir().'/olympra-policy-'.Str::uuid();
        mkdir($directory, 0700);
        file_put_contents($directory.'/ansible_ed25519', 'PRIVATE-TEST-ONLY');
        file_put_contents($directory.'/known_hosts', '192.0.2.20 ssh-ed25519 TEST');
        config(['olympra.ssh_directory' => $directory, 'olympra.ansible_runs_directory' => $directory.'/runs']);
        Process::fake(function ($process) use ($super) {
            $file = $process->command[array_search('--extra-vars', $process->command, true) + 1];
            $variables = json_decode(file_get_contents(substr($file, 1)), true);
            $this->assertSame([['name' => $super->ssh_username, 'publicKeys' => [$super->ssh_public_key], 'sudo' => true, 'managedId' => (string) $super->id]], $variables['olympra_users']);

            return Process::result(output: 'OLYMPRA_RESULT='.base64_encode(json_encode(['hosts' => ['olympra_target'], 'ok' => 2, 'changed' => 1])));
        });
        try {
            $result = app(AnsibleRunner::class)->run($server, 'access', app(PlaybookSource::class)->snapshot('access'));
            $this->assertSame(2, $result['ok']);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_changed_role_during_ansible_does_not_report_old_rights_as_applied(): void
    {
        $super = $this->person('Super Person', 'admin');
        $manager = $this->person('Christian Winkel', 'operator', ['team-a']);
        $server = $this->server($super);
        app(AutomaticSshAccess::class)->synchronize($server);
        $run = ManagementRun::firstOrFail();
        $target = $this->mock(VmManagementTarget::class);
        $target->shouldReceive('inspect')->once();
        $runner = $this->mock(AnsibleRunner::class);
        $runner->shouldReceive('run')->once()->andReturnUsing(function () use ($manager): array {
            $manager->update(['role' => 'viewer']);

            return ['ok' => 2, 'changed' => 1];
        });
        (new RunManagement($run->id))->handle($runner, $target);
        $this->assertSame('superseded', $run->fresh()->state);
        $this->assertSame('queued', $server->fresh()->ssh_sync_state);
        Queue::assertPushed(ReconcileSshAccess::class);
    }
}
