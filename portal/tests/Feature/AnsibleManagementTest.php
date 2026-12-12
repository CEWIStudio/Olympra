<?php

namespace Tests\Feature;

use App\Http\Controllers\ManagementController;
use App\Jobs\RunManagement;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\AnsibleRunner;
use App\Services\PlaybookSource;
use App\Services\VmManagementTarget;
use App\Services\VmSshAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

class AnsibleManagementTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/olympra-ansible-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        config(['olympra.ansible_runs_directory' => $this->directory.'/runs', 'olympra.ssh_directory' => $this->directory]);
        file_put_contents($this->directory.'/ansible_ed25519', 'PRIVATE-KEY-FIXTURE');
        file_put_contents($this->directory.'/known_hosts', '192.0.2.20 ssh-ed25519 FIXTURE');
        Setting::saveCurrent(Setting::current());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function actor(string $role = 'admin'): User
    {
        return User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'local_login_enabled' => true, 'managed_locally' => true]);
    }

    private function server(User $actor, bool $ready = true): ManagedServer
    {
        $server = ManagedServer::create(['name' => 'vm', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'ansible_ready' => $ready, 'groups' => [], 'subjects' => [], 'ssh_access' => []]);
        VmProvision::create(['server_id' => $server->id, 'user_id' => $actor->id, 'vmid' => 100, 'cluster_key' => str_repeat('a', 64), 'state' => 'succeeded', 'stage' => 'ready', 'plan' => ['name' => 'vm', 'node' => 'pve1']]);

        return $server;
    }

    private function gitlab(): array
    {
        $config = [...ManagementController::defaults(), 'source' => 'gitlab', 'projectId' => 42, 'ref' => 'production', 'token' => 'private-gitlab-fixture'];
        Setting::saveCurrent([...Setting::current(), 'gitlabUrl' => 'https://gitlab.example.test', 'ansible' => $config]);

        return $config;
    }

    private function zip(array $files): string
    {
        $path = $this->directory.'/fixture-'.bin2hex(random_bytes(4)).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    public function test_gitlab_settings_require_admin_and_never_return_stored_tokens_or_psk(): void
    {
        $data = $this->gitlab();
        $data['defaults']['zabbix']['psk'] = str_repeat('a', 64);
        $this->actingAs($this->actor('viewer'))->postJson('/api/ansible/settings', $data)->assertForbidden();
        $this->actingAs($this->actor())->postJson('/api/ansible/settings', $data)->assertOk();
        $this->getJson('/api/ansible/settings')->assertOk()->assertJsonPath('token', '')->assertJsonPath('hasToken', true)->assertJsonPath('defaults.zabbix.psk', '')->assertJsonPath('defaults.zabbix.hasPsk', true);
        $response = $this->getJson('/api/settings')->assertOk();
        $this->assertStringNotContainsString('private-gitlab-fixture', $response->getContent());
        $this->assertStringNotContainsString(str_repeat('a', 64), $response->getContent());
        $data['accessPlaybook'] = '../root.yml';
        $this->postJson('/api/ansible/settings', $data)->assertUnprocessable();
    }

    public function test_gitlab_commit_is_pinned_and_archive_uses_that_sha_after_branch_changes(): void
    {
        $this->gitlab();
        $sha = str_repeat('a', 40);
        $archive = $this->zip(['project-'.$sha.'/managed-access.yml' => '---\n# From GitLab']);
        Http::fake(function ($request) use ($sha, $archive) {
            $this->assertSame(['private-gitlab-fixture'], $request->header('PRIVATE-TOKEN'));
            if (str_contains($request->url(), '/commits/')) {
                return Http::response(['id' => $sha]);
            }
            $this->assertSame($sha, $request['sha']);

            return Http::response(file_get_contents($archive));
        });
        $source = app(PlaybookSource::class)->snapshot('access');
        $this->assertSame($sha, $source['commit']);
        $settings = Setting::current();
        $settings['ansible']['ref'] = 'another-branch';
        Setting::saveCurrent($settings);
        $config = Setting::current();
        $config['ansible']['ref'] = 'different-branch';
        Setting::saveCurrent($config);
        $path = app(PlaybookSource::class)->materialize($source, $this->directory);
        $this->assertStringContainsString('From GitLab', file_get_contents($path));
        $this->assertFileDoesNotExist($this->directory.'/repository.zip');
    }

    public function test_gitlab_errors_never_fall_back_to_bundled_playbooks(): void
    {
        $this->gitlab();
        Http::fake(['*' => Http::response([], 403)]);
        $this->expectException(HttpException::class);
        app(PlaybookSource::class)->snapshot('access');
    }

    public function test_archive_rejects_path_traversal_before_extracting(): void
    {
        $archive = $this->zip(['project/good.yml' => 'safe', 'project/../../escaped.yml' => 'bad']);
        try {
            app(PlaybookSource::class)->extract($archive, $this->directory.'/repository');
            $this->fail('Unsafe archive accepted');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        $this->assertDirectoryDoesNotExist($this->directory.'/repository');
        $this->assertFileDoesNotExist($this->directory.'/escaped.yml');
    }

    public function test_separate_packages_and_zabbix_changes_preserve_the_other_saved_component(): void
    {
        Queue::fake();
        $actor = $this->actor();
        $server = $this->server($actor);
        $profile = PlaybookSource::defaults()['defaults'];
        $profile['packages'] = ['curl'];
        $profile['zabbix'] = [...$profile['zabbix'], 'enabled' => true, 'server' => '192.0.2.10', 'activeServer' => '192.0.2.10', 'psk' => str_repeat('a', 64), 'hostname' => 'vm'];
        $server->update(['software_profile' => $profile]);
        $this->actingAs($actor);
        $this->postJson('/api/servers/'.$server->id.'/management', ['action' => 'software', 'component' => 'packages', 'packages' => ['htop']])->assertAccepted();
        $this->assertSame(['htop'], $server->fresh()->software_profile['packages']);
        $this->assertSame(str_repeat('a', 64), $server->fresh()->software_profile['zabbix']['psk']);
        $this->assertSame('192.0.2.10', $server->fresh()->software_profile['zabbix']['server']);
        $zabbix = [...$profile['zabbix'], 'server' => '192.0.2.20', 'activeServer' => '192.0.2.20', 'psk' => ''];
        $id = $this->postJson('/api/servers/'.$server->id.'/management', ['action' => 'software', 'component' => 'zabbix', 'zabbix' => $zabbix])->assertAccepted()->json('id');
        $this->assertSame(['htop'], $server->fresh()->software_profile['packages']);
        $this->assertSame('192.0.2.20', $server->fresh()->software_profile['zabbix']['server']);
        $this->assertSame(str_repeat('a', 64), $server->fresh()->software_profile['zabbix']['psk']);
        $this->assertSame($server->fresh()->software_profile, ManagementRun::findOrFail($id)->plan['profile']);
        Queue::assertPushed(RunManagement::class, 2);
        $this->postJson('/api/servers/'.$server->id.'/management', ['action' => 'software', 'component' => 'invalid'])->assertUnprocessable();
    }

    public function test_update_is_queued_with_frozen_source_and_reboot_is_opt_in(): void
    {
        Queue::fake();
        $admin = $this->actor();
        $server = $this->server($admin);
        $this->actingAs($admin)->postJson('/api/servers/'.$server->id.'/management', ['action' => 'update'])->assertAccepted();
        $run = ManagementRun::firstOrFail();
        $this->assertFalse($run->plan['reboot']);
        $this->assertSame('update.yml', $run->plan['source']['playbook']);
        Queue::assertPushed(RunManagement::class);
        $this->actingAs($this->actor('operator'))->postJson('/api/servers/'.$server->id.'/management', ['action' => 'update', 'reboot' => true])->assertForbidden();
    }

    public function test_software_profile_inherits_central_zabbix_psk_and_is_redacted_in_ui(): void
    {
        Queue::fake();
        $admin = $this->actor();
        $server = $this->server($admin);
        $settings = ManagementController::defaults();
        $settings['defaults']['zabbix'] = ['enabled' => true, 'server' => '192.0.2.50', 'activeServer' => 'zabbix.example.test', 'hostname' => '', 'psk' => str_repeat('b', 64), 'pskIdentity' => 'host'];
        Setting::saveCurrent([...Setting::current(), 'ansible' => $settings]);
        $profile = $settings['defaults'];
        $profile['zabbix']['psk'] = null;
        $this->actingAs($admin)->postJson('/api/servers/'.$server->id.'/management', ['action' => 'software', ...$profile])->assertAccepted();
        $this->assertSame(str_repeat('b', 64), $server->fresh()->software_profile['zabbix']['psk']);
        $response = $this->getJson('/api/servers/'.$server->id.'/management')->assertOk()->assertJsonPath('profile.zabbix.psk', '');
        $this->assertStringNotContainsString(str_repeat('b', 64), $response->getContent());
        $this->assertStringNotContainsString(str_repeat('b', 64), ManagementRun::firstOrFail()->toJson());
    }

    public function test_prepared_import_allows_admin_updates_and_checks_guest_identity_before_execution(): void
    {
        Queue::fake();
        $admin = $this->actor();
        $operator = $this->actor('operator');
        $server = ManagedServer::create([
            'name' => 'edge', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps',
            'groups' => [], 'subjects' => [$operator->subject], 'external_vmid' => 101,
            'external_cluster' => str_repeat('a', 64), 'external_identity' => str_repeat('b', 64),
        ]);
        $path = '/api/servers/'.$server->id.'/management';
        $this->actingAs($admin)->postJson($path, ['action' => 'update'])->assertForbidden();
        $server->update(['ansible_ready' => true]);
        $this->actingAs($operator)->postJson($path, ['action' => 'update'])->assertForbidden();
        $this->actingAs($admin)->getJson($path)->assertOk()->assertJsonPath('supported', true);
        $this->postJson($path, ['action' => 'prepare', 'confirm' => true])->assertForbidden();
        $id = $this->postJson($path, ['action' => 'update'])->assertAccepted()->json('id');
        Queue::assertPushed(RunManagement::class, 1);
        $target = \Mockery::mock(VmManagementTarget::class);
        $target->shouldReceive('inspect')->once()->withArgs(fn (ManagedServer $vm, bool $verify): bool => $vm->is($server) && $verify)->andReturn([]);
        $runner = \Mockery::mock(AnsibleRunner::class);
        $runner->shouldReceive('run')->once()->andReturn(['ok' => 1]);
        (new RunManagement($id))->handle($runner, $target);
        $this->assertSame('succeeded', ManagementRun::findOrFail($id)->state);
        $this->assertFalse($server->manageableBy($admin));
        $server->update(['coolify' => ['state' => 'ready']]);
        $this->assertTrue($server->acceptsStacksFrom($admin));
        $this->assertFalse($server->acceptsStacksFrom($operator));
        $server->update(['ansible_ready' => false]);
        $this->assertFalse($server->acceptsStacksFrom($admin));
    }

    public function test_management_worker_checks_actor_and_does_not_repeat_successful_updates(): void
    {
        $admin = $this->actor();
        $server = $this->server($admin);
        $run = ManagementRun::create(['server_id' => $server->id, 'user_id' => $admin->id, 'action' => 'update', 'state' => 'queued', 'plan' => ['source' => app(PlaybookSource::class)->snapshot('update'), 'reboot' => false]]);
        $runner = \Mockery::mock(AnsibleRunner::class);
        $runner->shouldReceive('run')->once()->withArgs(fn ($host, $action, $source, $profile, $reboot) => $host->id === $server->id && $action === 'update' && ! $reboot)->andReturn(['ok' => 2, 'changed' => 1, 'rebootRequired' => true]);
        $target = \Mockery::mock(VmManagementTarget::class);
        $target->shouldReceive('inspect')->once()->andReturn([]);
        (new RunManagement($run->id))->handle($runner, $target);
        (new RunManagement($run->id))->handle($runner, $target);
        $this->assertSame('succeeded', $run->fresh()->state);
        $this->assertTrue($run->fresh()->result['rebootRequired']);
        $admin->update(['is_active' => false]);
        $run->refresh();
        $run->update(['state' => 'queued']);
        (new RunManagement($run->id))->handle($runner, $target);
        $this->assertSame('failed', $run->fresh()->state);
    }

    public function test_prepare_is_the_only_management_action_that_bootstraps_via_guest_agent(): void
    {
        $admin = $this->actor();
        $server = $this->server($admin, false);
        $run = ManagementRun::create(['server_id' => $server->id, 'user_id' => $admin->id, 'action' => 'prepare', 'state' => 'queued', 'plan' => ['source' => app(PlaybookSource::class)->snapshot('prepare')]]);
        $runner = \Mockery::mock(AnsibleRunner::class);
        $runner->shouldReceive('run')->once()->andReturn(['ok' => 2, 'changed' => 0]);
        $target = \Mockery::mock(VmManagementTarget::class);
        $target->shouldReceive('prepare')->once()->andReturnNull();
        (new RunManagement($run->id))->handle($runner, $target);
        $this->assertTrue($server->fresh()->ansible_ready);
    }

    public function test_ansible_process_has_strict_ssh_inventory_and_private_vars_are_cleaned_up(): void
    {
        $admin = $this->actor();
        $server = $this->server($admin);
        Process::fake(function ($process) {
            $inventory = json_decode(file_get_contents($process->path.'/inventory.json'), true);
            $host = $inventory['all']['children']['managed']['hosts']['olympra_target'];
            $this->assertSame('olympra-automation', $host['ansible_user']);
            $this->assertStringContainsString('StrictHostKeyChecking=yes', $host['ansible_ssh_common_args']);
            $this->assertStringContainsString('ansible_ed25519', $host['ansible_ssh_private_key_file']);
            $this->assertStringNotContainsString('PRIVATE-KEY-FIXTURE', json_encode($inventory));
            $this->assertStringNotContainsString(str_repeat('c', 64), json_encode($process->command));

            return Process::result(output: 'OLYMPRA_RESULT='.base64_encode(json_encode(['hosts' => ['olympra_target'], 'ok' => 4, 'changed' => 2, 'failed' => 0, 'unreachable' => 0, 'rebootRequired' => false]))."\n");
        });
        $result = app(AnsibleRunner::class)->run($server, 'software', app(PlaybookSource::class)->snapshot('software'), ['zabbix' => ['enabled' => true, 'psk' => str_repeat('c', 64)], 'packages' => []]);
        $this->assertSame(2, $result['changed']);
        $this->assertSame([], glob($this->directory.'/runs/*'));
    }

    public function test_source_change_does_not_run_an_old_job_against_a_new_gitlab_project(): void
    {
        $this->gitlab();
        $source = ['source' => 'gitlab', 'projectId' => 1, 'origin' => hash('sha256', 'https://gitlab.example.test'), 'commit' => str_repeat('a', 40), 'playbook' => 'managed-access.yml'];
        Http::preventStrayRequests();
        try {
            app(PlaybookSource::class)->materialize($source, $this->directory);
            $this->fail('Source change accepted');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        Http::assertNothingSent();
    }

    public function test_gitlab_outage_marks_access_as_failed_without_using_bundled_playbooks(): void
    {
        Queue::fake();
        $admin = $this->actor();
        $server = $this->server($admin);
        $this->gitlab();
        Http::fake(['*' => Http::response([], 503)]);
        $state = app(VmSshAccess::class)->queue($server, $admin->id);
        $this->assertSame('failed', $state);
        $this->assertSame('failed', $server->fresh()->ssh_sync_state);
        $run = ManagementRun::firstOrFail();
        $this->assertSame('gitlab', $run->plan['source']['source']);
        $this->assertSame('failed', $run->state);
        Queue::assertNothingPushed();
    }

    public function test_ansible_with_no_target_host_cannot_report_a_successful_apply(): void
    {
        $admin = $this->actor();
        $server = $this->server($admin);
        Process::fake(['*' => Process::result(output: 'OLYMPRA_RESULT='.base64_encode(json_encode(['hosts' => [], 'ok' => 0, 'failed' => 0, 'unreachable' => 0]))."\n")]);
        try {
            app(AnsibleRunner::class)->run($server, 'access', app(PlaybookSource::class)->snapshot('access'));
            $this->fail('No-host playbook was marked successful');
        } catch (HttpException $error) {
            $this->assertSame(502, $error->getStatusCode());
        }
        $this->assertSame([], glob($this->directory.'/runs/*'));
    }

    public function test_obsolete_software_profile_does_not_override_a_newer_profile(): void
    {
        $admin = $this->actor();
        $server = $this->server($admin);
        $server->update(['software_revision' => 2]);
        $run = ManagementRun::create(['server_id' => $server->id, 'user_id' => $admin->id, 'action' => 'software', 'state' => 'queued',
            'plan' => ['source' => app(PlaybookSource::class)->snapshot('software'), 'profileRevision' => 1]]);
        $runner = \Mockery::mock(AnsibleRunner::class);
        $runner->shouldNotReceive('run');
        $target = \Mockery::mock(VmManagementTarget::class);
        $target->shouldNotReceive('inspect');
        (new RunManagement($run->id))->handle($runner, $target);
        $this->assertSame('superseded', $run->fresh()->state);
    }

    public function test_ansible_migration_keeps_existing_ssh_grants_accounts_and_gitlab_settings(): void
    {
        $admin = $this->actor();
        $server = $this->server($admin);
        $server->update(['ssh_access' => [['userId' => $admin->id, 'sudo' => false]]]);
        $config = $this->gitlab();
        $migration = require database_path('migrations/2026_11_17_122102_add_ansible_management.php');
        $migration->down();
        $migration->up();
        $this->assertSame([['userId' => $admin->id, 'sudo' => false]], $server->fresh()->ssh_access);
        $this->assertFalse($server->fresh()->ansible_ready);
        $this->assertSame($admin->subject, $admin->fresh()->subject);
        $this->assertSame($config['token'], Setting::current()['ansible']['token']);
        $this->assertDatabaseCount('management_runs', 0);
    }
}
