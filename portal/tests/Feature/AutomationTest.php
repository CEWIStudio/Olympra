<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Jobs\ProvisionVm;
use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\GitlabAccount;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Models\ZabbixHostRegistration;
use App\Services\AnsibleRunner;
use App\Services\GuestBootstrap;
use App\Services\Identity;
use App\Services\OpenTofuRunner;
use App\Services\Target;
use App\Services\ZabbixRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AutomationTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFAKEtestKey fixture';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
    }

    public function test_offline_access_is_requested_only_when_user_explicitly_authorizes_background_access(): void
    {
        Setting::saveCurrent([...Setting::current(), 'authMode' => 'authentik', 'oidc' => [...Setting::current()['oidc'], 'clientId' => 'client', 'clientSecret' => 'secret']]);
        $normal = $this->get('/auth/authentik/redirect')->assertRedirect();
        $this->assertStringNotContainsString('offline_access', $normal->headers->get('Location'));
        $offline = $this->get('/auth/authentik/redirect?offline=1')->assertRedirect();
        $this->assertStringContainsString('offline_access', $offline->headers->get('Location'));
    }

    private function environment(): array
    {
        Setting::saveCurrent([...Setting::current(), 'gitlabUrl' => 'https://gitlab.example',
            'proxmox' => ['url' => 'https://pve.example:8006', 'tokenId' => 'olympra@pve!test', 'tokenSecret' => 'secret-proxmox']]);
        $owner = User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin', 'groups' => []]);
        $server = ManagedServer::create(['name' => 'Existing', 'host' => '192.0.2.10', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => ['team-a'], 'subjects' => []]);
        $app = Application::create(['server_id' => $server->id, 'user_id' => $owner->id, 'slug' => 'demo', 'project' => 123,
            'port' => 20080, 'container_port' => 8080, 'auto_deploy' => true, 'auto_branch' => 'main', 'webhook_secret_hash' => hash('sha256', 'hook-test-secret')]);
        GitlabAccount::create(['user_id' => $owner->id, 'base' => 'https://gitlab.example', 'token' => 'personal-secret', 'username' => 'owner']);

        return [$owner, $server, $app];
    }

    public function test_github_deployment_requires_signed_push_to_configured_branch_and_deduplicates(): void
    {
        [$owner, , $app] = $this->environment();
        $app->update(['engine' => 'coolify', 'auto_deploy' => false, 'provider_data' => [
            'repositoryProvider' => 'github', 'repository' => 'Org/Demo', 'repositoryToken' => 'test', 'branch' => 'main',
        ]]);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.github.com/repos/Org/Demo/commits/main' => Http::response(['sha' => self::SHA]),
            'https://api.github.com/repos/Org/Demo' => Http::response(['id' => 123, 'full_name' => 'Org/Demo'])]);
        $path = '/api/apps/'.$app->id.'/autodeploy';
        $this->actingAs($owner)->postJson($path, ['enabled' => true, 'branch' => 'dev'])->assertUnprocessable();
        $secret = $this->postJson($path, ['enabled' => true, 'branch' => 'main'])->assertOk()->json('secret');
        $send = function (array $changes = [], bool $valid = true) use ($app, $secret) {
            $payload = array_replace(['repository' => ['id' => 123], 'ref' => 'refs/heads/main', 'after' => self::SHA], $changes);

            return $this->postJson('/hooks/github/'.$app->id, $payload, ['X-GitHub-Event' => 'push',
                'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($payload), $valid ? $secret : 'wrong')]);
        };
        $send([], false)->assertForbidden();
        $send(['repository' => ['id' => 124]])->assertForbidden();
        $send(['ref' => 'refs/heads/other'])->assertJsonPath('ignored', true);
        $send(['deleted' => true])->assertJsonPath('ignored', true);
        $send(['after' => 'invalid'])->assertUnprocessable();
        $send()->assertStatus(202);
        $send()->assertJsonPath('duplicate', true);
        $this->postJson($path, ['enabled' => false])->assertOk();
        $send()->assertForbidden();
        $this->assertDatabaseCount('deployments', 1);
        $this->assertDatabaseHas('deployments', ['application_id' => $app->id, 'automatic' => true, 'sha' => self::SHA]);
    }

    private function push(Application $app, array $changes = []): TestResponse
    {
        return $this->withHeaders(['X-Gitlab-Token' => 'hook-test-secret', 'X-Gitlab-Event' => 'Push Hook'])->postJson('/hooks/gitlab/'.$app->id,
            [...['object_kind' => 'push', 'project_id' => 123, 'ref' => 'refs/heads/main', 'after' => self::SHA], ...$changes]);
    }

    public function test_new_webhook_delivery_can_deploy_an_old_commit_again(): void
    {
        [, , $app] = $this->environment();
        Queue::fake([RunDeployment::class]);
        $this->withHeader('Idempotency-Key', 'push-first')->push($app)->assertAccepted();
        $this->push($app)->assertOk()->assertJsonPath('duplicate', true);
        $this->withHeader('Idempotency-Key', 'push-second')->push($app, ['after' => str_repeat('e', 40)])->assertAccepted();
        $this->withHeader('Idempotency-Key', 'push-return')->push($app)->assertAccepted();
        $this->push($app)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('deployments', 3);
    }

    public function test_distinct_legacy_pushes_can_share_a_recursive_event_id(): void
    {
        [, , $app] = $this->environment();
        Queue::fake([RunDeployment::class]);
        $this->withHeader('X-Gitlab-Event-UUID', 'recursive-event')->push($app)->assertAccepted();
        $this->push($app, ['after' => str_repeat('d', 40)])->assertAccepted();
        $this->push($app, ['after' => str_repeat('d', 40)])->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('deployments', 2);
    }

    private function plan(): array
    {
        return ['name' => 'new-test', 'vmid' => 101, 'template' => 9000, 'node' => 'pve1', 'storage' => 'local-lvm', 'pool' => 'test-pool', 'bridge' => 'vmbr0',
            'cores' => 2, 'memory' => 2048, 'diskGiB' => null, 'ipv4' => null, 'gateway' => null, 'groups' => ['team-a'], 'subjects' => [],
            'sshUsers' => []];
    }

    private function proxmoxResponses(bool $cloneFails = false): void
    {
        $this->mock(OpenTofuRunner::class)->shouldReceive('create')->andReturnUsing(function ($row, $desired) use ($cloneFails): array {
            abort_if($cloneFails, 502, 'OpenTofu apply mislukt.');
            $this->assertSame('opentofu', $row->plan['engine']);
            $this->assertSame(self::KEY, $desired['publicKey']);
            $this->assertSame($row->id, $desired['uuid']);

            return ['action' => 'create', 'changes' => []];
        });
        Http::preventStrayRequests();
        Sleep::fake();
        Http::fake(function ($request) use ($cloneFails) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api2/json/cluster/resources') {
                return Http::response(['data' => [['type' => 'node', 'node' => 'pve1'], ['type' => 'qemu', 'vmid' => 9000, 'node' => 'pve1', 'template' => 1, 'name' => 'template'], ['type' => 'storage', 'storage' => 'local-lvm', 'node' => 'pve1']]]);
            }
            if (str_ends_with($path, '/storage')) {
                return Http::response(['data' => [['storage' => 'local-lvm', 'active' => 1, 'enabled' => 1, 'content' => 'images', 'avail' => 100 * 1024 ** 3]]]);
            }
            if (str_ends_with($path, '/network')) {
                return Http::response(['data' => [['iface' => 'vmbr0', 'type' => 'bridge', 'active' => 1]]]);
            }
            if ($path === '/api2/json/cluster/nextid') {
                return Http::response(['data' => '101']);
            }
            if (str_ends_with($path, '/9000/config')) {
                return Http::response(['data' => ['ide2' => 'local-lvm:vm-9000-cloudinit,media=cdrom', 'scsi0' => 'local-lvm:disk,size=8G']]);
            }
            if (str_ends_with($path, '/clone')) {
                return Http::response(['data' => 'UPID:pve1:clone'], $cloneFails ? 500 : 200);
            }
            if (str_contains($path, '/tasks/')) {
                return Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]);
            }
            if (str_ends_with($path, '/101/config')) {
                return Http::response(['data' => $request->method() === 'GET' ? ['net0' => 'virtio=AA:BB:CC:DD:EE:FF,bridge=vmbr0', 'scsi0' => 'local-lvm:disk,size=8G'] : null]);
            }
            if (str_ends_with($path, '/status/start')) {
                return Http::response(['data' => 'UPID:pve1:start']);
            }
            if (str_ends_with($path, '/agent/ping')) {
                return Http::response(['data' => ['result' => new \stdClass]]);
            }
            if (str_ends_with($path, '/agent/exec')) {
                return Http::response(['data' => ['pid' => 42]]);
            }
            if (str_ends_with($path, '/agent/exec-status')) {
                return Http::response(['message' => 'guest-exec-status: PID not found'], 500);
            }
            if (str_ends_with($path, '/agent/network-get-interfaces')) {
                return Http::response(['data' => ['result' => [['hardware-address' => 'AA:BB:CC:DD:EE:FF', 'ip-addresses' => [['ip-address-type' => 'ipv4', 'ip-address' => '10.20.30.40']]]]]]);
            }
            if (str_ends_with($path, '/agent/file-read')) {
                if (str_starts_with($request['file'], '/run/olympra-bootstrap/')) {
                    static $reads = 0;

                    return match (++$reads) {
                        1 => Http::response(['message' => 'agent restarting'], 500),
                        2 => Http::response(['data' => ['content' => 'running']]),
                        default => Http::response(['data' => ['content' => 'exit:0']]),
                    };
                }

                return Http::response(['data' => ['content' => self::KEY]]);
            }
            throw new \RuntimeException('Unexpected test endpoint '.$request->method().' '.$path);
        });
    }

    private function bootstrapMock(): GuestBootstrap
    {
        $this->mock(AnsibleRunner::class)->shouldReceive('run')->andReturn(['ok' => 3, 'changed' => 1]);
        $mock = $this->mock(GuestBootstrap::class);
        $mock->shouldReceive('publicKey')->andReturn(self::KEY);
        $mock->shouldReceive('script')->andReturn('BOOTSTRAP');
        $mock->shouldReceive('trustHost')->with('10.20.30.40', self::KEY)->andReturnNull();

        return $mock;
    }

    public function test_webhook_is_authenticated_branch_bound_and_retries_are_deduplicated(): void
    {
        [$owner, $server, $app] = $this->environment();
        Queue::fake([RunDeployment::class]);
        Http::preventStrayRequests();
        $first = $this->push($app)->assertAccepted()->assertJsonPath('sha', self::SHA);
        $this->push($app)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('deployments', 1);
        $job = Deployment::firstOrFail();
        $this->assertTrue($job->automatic);
        $this->assertSame($owner->id, $job->user_id);
        Queue::assertPushed(RunDeployment::class, fn ($queued) => $queued->deploymentId === $first->json('id'));
        $this->assertStringNotContainsString('hook-test-secret', json_encode($job->toArray()));
        Http::assertNothingSent();
    }

    public function test_webhook_rejects_bad_secret_wrong_project_and_ignores_other_branches_or_deletion(): void
    {
        [, , $app] = $this->environment();
        Queue::fake([RunDeployment::class]);
        Http::preventStrayRequests();
        $this->withHeaders(['X-Gitlab-Token' => 'wrong', 'X-Gitlab-Event' => 'Push Hook'])->postJson('/hooks/gitlab/'.$app->id, [])->assertForbidden();
        $this->push($app, ['project_id' => 999])->assertForbidden();
        $this->push($app, ['ref' => 'refs/heads/other'])->assertOk()->assertJsonPath('ignored', true);
        $this->push($app, ['after' => str_repeat('0', 40)])->assertOk()->assertJsonPath('ignored', true);
        $this->push($app, ['object_kind' => 'merge_request'])->assertUnprocessable();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('deployments', 0);
        Http::assertNothingSent();
    }

    public function test_webhook_registration_happens_from_olympra_with_tls_and_never_returns_secret(): void
    {
        [$owner, , $app] = $this->environment();
        $this->actingAs($owner);
        Http::preventStrayRequests();
        Http::fake(['https://gitlab.example/api/v4/projects/123/repository/commits/main' => Http::response(['id' => self::SHA]),
            'https://gitlab.example/api/v4/projects/123/hooks' => Http::response(['id' => 77])]);
        $response = $this->postJson('/api/apps/'.$app->id.'/autodeploy', ['enabled' => true, 'branch' => 'main'])->assertOk()->assertJsonPath('enabled', true);
        $this->assertTrue($app->fresh()->auto_deploy);
        $this->assertSame(77, (int) $app->fresh()->gitlab_hook_id);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/hooks') && $request->method() === 'POST'
            && $request['enable_ssl_verification'] === true && $request['push_events_branch_filter'] === 'main'
            && strlen($request['token']) === 64 && $request->hasHeader('PRIVATE-TOKEN', 'personal-secret'));
        $response->assertJsonMissingPath('token');
        $response->assertJsonMissingPath('webhook_secret_hash');
    }

    public function test_failed_gitlab_registration_leaves_auto_deploy_disabled(): void
    {
        [$owner, , $app] = $this->environment();
        $this->actingAs($owner);
        Http::preventStrayRequests();
        Http::fake(['*repository/commits/main' => Http::response(['id' => self::SHA]), '*projects/123/hooks' => Http::response([], 403)]);
        $this->postJson('/api/apps/'.$app->id.'/autodeploy', ['enabled' => true, 'branch' => 'main'])->assertStatus(502);
        $this->assertFalse($app->fresh()->auto_deploy);
        $this->assertNull($app->fresh()->webhook_secret_hash);
    }

    public function test_queued_webhook_is_cancelled_when_disabled_and_old_branch_commits_are_superseded(): void
    {
        [$owner, $server, $app] = $this->environment();
        Queue::fake([RunDeployment::class]);
        $jobId = $this->push($app)->assertAccepted()->json('id');
        $this->actingAs($owner)->postJson('/api/apps/'.$app->id.'/autodeploy', ['enabled' => false])->assertOk();
        $target = $this->mock(Target::class);
        $target->shouldNotReceive('run');
        Http::preventStrayRequests();
        (new RunDeployment($jobId))->handle($target, app(Identity::class));
        $this->assertSame('failed', Deployment::findOrFail($jobId)->state);
        Http::assertNothingSent();
        $app->refresh()->update(['auto_deploy' => true, 'webhook_secret_hash' => hash('sha256', 'hook-test-secret')]);
        $old = Deployment::findOrFail($jobId);
        $old->update(['state' => 'queued']);
        Http::fake(['*repository/commits/'.self::SHA => Http::response(['id' => self::SHA]), '*repository/commits/main' => Http::response(['id' => str_repeat('b', 40)])]);
        (new RunDeployment($old->id))->handle($target, app(Identity::class));
        $this->assertSame('superseded', $old->fresh()->state);
    }

    public function test_expired_authentik_identity_refreshes_rotates_token_and_checks_current_groups(): void
    {
        $this->freezeTime();
        Setting::saveCurrent([...Setting::current(), 'authMode' => 'authentik']);
        $user = User::factory()->create(['subject' => 'authentik:alice', 'role' => 'operator', 'groups' => ['olympra-operators'],
            'authentik_token' => 'expired-access', 'authentik_refresh_token' => 'old-refresh', 'identity_expires_at' => now()->subMinute()]);
        Http::preventStrayRequests();
        Http::fake(['https://auth.dero-groep.nl/application/o/token/' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 900]),
            'https://auth.dero-groep.nl/application/o/userinfo/' => Http::response(['sub' => 'alice', 'groups' => ['olympra-operators']])]);
        app(Identity::class)->refresh($user, true);
        $this->assertSame('new-refresh', $user->fresh()->authentik_refresh_token);
        $this->assertSame('operator', $user->role);
        $this->assertStringNotContainsString('new-refresh', DB::table('users')->where('id', $user->id)->value('authentik_refresh_token'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/token/') && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'old-refresh');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/userinfo/') && $request->hasHeader('Authorization', 'Bearer new-access'));
    }

    public function test_only_admin_can_provision_and_invalid_or_occupied_vmids_are_not_queued(): void
    {
        [$owner] = $this->environment();
        Queue::fake([ProvisionVm::class]);
        Http::preventStrayRequests();
        $this->getJson('/api/proxmox/catalog')->assertUnauthorized();
        foreach (['viewer', 'operator'] as $role) {
            $user = User::factory()->create(['subject' => 'local:breakglass:'.$role, 'role' => $role]);
            // Use the local account shape only to isolate the endpoint's explicit role boundary.
            $this->withoutMiddleware(RefreshIdentity::class)->actingAs($user)->postJson('/api/proxmox/provisions', $this->plan())->assertForbidden();
        }
        $this->actingAs($owner)->postJson('/api/proxmox/provisions', [...$this->plan(), 'sshUsers' => [['name' => 'root', 'sudo' => true, 'publicKeys' => [self::KEY]]]])->assertUnprocessable();
        $this->bootstrapMock();
        $this->proxmoxResponses();
        $this->postJson('/api/proxmox/provisions', [...$this->plan(), 'vmid' => 9000])->assertConflict();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('vm_provisions', 0);
    }

    public function test_database_host_resource_minima_are_checked_before_contacting_proxmox(): void
    {
        [$owner] = $this->environment();
        $this->actingAs($owner);
        Queue::fake([ProvisionVm::class]);
        Http::fake();

        $this->postJson('/api/proxmox/provisions', [...$this->plan(), 'profile' => 'database',
            'environment' => 'test', 'cores' => 1, 'memory' => 3072, 'diskGiB' => 29])
            ->assertJsonValidationErrors(['cores', 'memory', 'diskGiB']);
        $this->postJson('/api/proxmox/provisions', [...$this->plan(), 'profile' => 'database-test',
            'cores' => 2, 'memory' => 4096, 'diskGiB' => null])
            ->assertJsonValidationErrors('diskGiB');

        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_new_vm_inherits_central_zabbix_defaults_and_uses_its_own_hostname(): void
    {
        [$owner] = $this->environment();
        $this->actingAs($owner);
        Queue::fake([ProvisionVm::class]);
        $this->bootstrapMock();
        $this->proxmoxResponses();
        $this->postJson('/api/zabbix/settings', ['enabled' => true, 'server' => 'zabbix.example.test', 'activeServer' => 'proxy.example.test', 'psk' => str_repeat('b', 64), 'pskIdentity' => 'new-vms'])->assertOk();
        $id = $this->postJson('/api/proxmox/provisions', $this->plan())->assertAccepted()->json('id');
        $row = VmProvision::findOrFail($id);
        $this->assertSame('/srv/olympra', $row->plan['vmRoot']);
        $this->putJson('/api/system/vm-paths', ['root' => '/srv/dse'])->assertOk();
        $this->assertSame('/srv/olympra', $row->fresh()->plan['vmRoot']);
        $this->assertTrue($row->plan['applySoftware']);
        $this->assertTrue($row->plan['softwareProfile']['zabbix']['enabled']);
        $this->assertSame('zabbix.example.test', $row->plan['softwareProfile']['zabbix']['server']);
        $this->assertSame('proxy.example.test', $row->plan['softwareProfile']['zabbix']['activeServer']);
        $this->assertSame('new-test', $row->plan['softwareProfile']['zabbix']['hostname']);
        $this->assertSame(str_repeat('b', 64), $row->plan['softwareProfile']['zabbix']['psk']);
        $this->assertStringNotContainsString(str_repeat('b', 64), DB::table('vm_provisions')->where('id', $id)->value('plan'));
        $this->postJson('/api/zabbix/settings', ['enabled' => true, 'server' => 'changed.example.test', 'activeServer' => 'changed.example.test'])->assertOk();
        $this->assertSame('zabbix.example.test', $row->fresh()->plan['softwareProfile']['zabbix']['server']);
        $id = $this->postJson('/api/proxmox/provisions', [...$this->plan(), 'vmid' => 102, 'applySoftware' => false])->assertAccepted()->json('id');
        $this->assertArrayNotHasKey('softwareProfile', VmProvision::findOrFail($id)->plan);
    }

    public function test_vm_clone_cloud_init_bootstrap_host_trust_and_registration_complete_without_foreman(): void
    {
        [$owner] = $this->environment();
        $this->actingAs($owner);
        Queue::fake([ProvisionVm::class]);
        $bootstrap = $this->bootstrapMock();
        $this->proxmoxResponses();
        $id = $this->postJson('/api/proxmox/provisions', $this->plan())->assertAccepted()->assertJsonPath('vmid', 101)->json('id');
        Queue::assertPushed(ProvisionVm::class, fn ($job) => $job->provisionId === $id && $job->queue === 'provisioning');
        $this->assertStringNotContainsString('alice', DB::table('vm_provisions')->where('id', $id)->value('plan'));
        $target = $this->mock(Target::class);
        $target->shouldReceive('run')->once()->withArgs(fn ($server, $payload) => $server->host === '10.20.30.40' && $server->ssh_user === 'olympra-apps' && $payload === ['action' => 'inventory'])->andReturn(['observedAt' => '2026-11-16T18:00:00Z', 'containers' => [], 'packages' => [], 'services' => []]);
        (new ProvisionVm($id))->handle($bootstrap, app(Identity::class), $target);
        $row = VmProvision::findOrFail($id);
        $this->assertSame('succeeded', $row->state, $row->result['error'] ?? '');
        $this->assertNotNull($row->server_id);
        $this->assertSame(['team-a'], ManagedServer::findOrFail($row->server_id)->groups);
        $this->assertSame('opentofu', $row->plan['engine']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/clone') || str_ends_with($request->url(), '/status/start') || $request->method() === 'PUT');
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/agent/file-read'));
        (new ProvisionVm($id))->handle($bootstrap, app(Identity::class), $target); // Redelivery must not clone twice.
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/agent/exec')));
        $clones = Http::recorded(fn ($request) => str_ends_with($request->url(), '/clone'));
        $this->assertCount(0, $clones);
    }

    public function test_zabbix_queue_failure_does_not_mark_successful_vm_as_failed_or_leak_error(): void
    {
        [$owner] = $this->environment();
        $this->actingAs($owner);
        Queue::fake([ProvisionVm::class]);
        $bootstrap = $this->bootstrapMock();
        $this->proxmoxResponses();
        $id = $this->postJson('/api/proxmox/provisions', $this->plan())->assertAccepted()->json('id');
        $this->partialMock(ZabbixRegistration::class)->shouldReceive('queue')->once()->withArgs(fn ($server) => VmProvision::where('server_id', $server->id)->where('state', 'succeeded')->exists())->andThrow(new \RuntimeException('PRIVATE-EXCEPTION-SECRET'));
        $target = $this->mock(Target::class);
        $target->shouldReceive('run')->once()->andReturn(['observedAt' => now()->toIso8601String(), 'containers' => [], 'packages' => [], 'services' => []]);
        (new ProvisionVm($id))->handle($bootstrap, app(Identity::class), $target);
        $row = VmProvision::findOrFail($id);
        $this->assertSame('succeeded', $row->state, $row->result['error'] ?? '');
        $this->assertNotNull($row->server_id);
        $registration = ZabbixHostRegistration::where('server_id', $row->server_id)->firstOrFail();
        $this->assertSame('failed', $registration->state);
        $this->assertStringNotContainsString('PRIVATE-EXCEPTION-SECRET', json_encode($registration->result));
    }

    public function test_duplicate_vm_request_is_rejected_and_failed_clone_is_never_deleted_or_adopted(): void
    {
        [$owner] = $this->environment();
        $this->actingAs($owner);
        Queue::fake([ProvisionVm::class]);
        $bootstrap = $this->bootstrapMock();
        $this->proxmoxResponses(true);
        $id = $this->postJson('/api/proxmox/provisions', $this->plan())->assertAccepted()->json('id');
        $this->postJson('/api/proxmox/provisions', $this->plan())->assertConflict();
        $target = $this->mock(Target::class);
        $target->shouldNotReceive('run');
        (new ProvisionVm($id))->handle($bootstrap, app(Identity::class), $target);
        $this->assertSame('failed', VmProvision::findOrFail($id)->state);
        $this->assertDatabaseMissing('managed_servers', ['host' => '10.20.30.40']);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
        Queue::assertPushed(ProvisionVm::class, 1);
    }

    public function test_webhook_does_not_require_browser_csrf_but_other_writes_still_do(): void
    {
        [$owner, , $app] = $this->environment();
        Queue::fake([RunDeployment::class]);
        $this->app['env'] = 'local';
        $this->push($app)->assertAccepted();
        $this->actingAs($owner)->postJson('/api/apps/'.$app->id.'/autodeploy', ['enabled' => false])->assertStatus(419);
        Queue::assertPushed(RunDeployment::class, 1);
    }

    public function test_current_branch_push_deploys_exact_sha_once_without_a_browser_session(): void
    {
        [, , $app] = $this->environment();
        Queue::fake([RunDeployment::class]);
        $id = $this->push($app)->assertAccepted()->json('id');
        Http::preventStrayRequests();
        Http::fake(['*repository/commits/*' => Http::response(['id' => self::SHA]), '*repository/archive.tar.gz*' => Http::response('gitlab-archive')]);
        $target = $this->mock(Target::class);
        $target->shouldReceive('run')->once()->withArgs(fn ($server, $payload) => $server->id === $app->server_id && $payload['sha'] === self::SHA
            && $payload['archive'] === base64_encode('gitlab-archive') && ! str_contains(json_encode($payload), 'personal-secret'))->andReturn(['status' => 'running']);
        (new RunDeployment($id))->handle($target, app(Identity::class));
        (new RunDeployment($id))->handle($target, app(Identity::class));
        $this->assertSame('succeeded', Deployment::findOrFail($id)->state);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/commits/main'));
        Queue::assertPushed(RunDeployment::class, 1);
    }

    public function test_other_user_cannot_change_webhook_and_owner_without_offline_grant_cannot_enable_it(): void
    {
        [, , $app] = $this->environment();
        $user = User::factory()->create(['subject' => 'authentik:other', 'role' => 'operator', 'groups' => ['team-a', 'olympra-operators'], 'identity_expires_at' => now()->addHour(), 'identity_checked_at' => now()]);
        $this->withoutMiddleware(RefreshIdentity::class)->actingAs($user);
        Http::preventStrayRequests();
        $this->postJson('/api/apps/'.$app->id.'/autodeploy', ['enabled' => true, 'branch' => 'main'])->assertNotFound();
        $app->update(['user_id' => $user->id]);
        $this->postJson('/api/apps/'.$app->id.'/autodeploy', ['enabled' => true, 'branch' => 'main'])->assertUnprocessable();
        $this->assertFalse($app->fresh()->auto_deploy);
        Http::assertNothingSent();
    }

    public function test_migration_preserves_existing_settings_credentials_and_hosts_and_does_not_enable_automation(): void
    {
        [$owner, $server, $app] = $this->environment();
        $password = $owner->password;
        $migration = require database_path('migrations/2026_11_16_183403_add_automation_and_provisioning.php');
        $migration->down();
        $migration->up();
        $this->assertSame($password, $owner->fresh()->password);
        $this->assertSame('192.0.2.10', $server->fresh()->host);
        $this->assertSame('personal-secret', GitlabAccount::where('user_id', $owner->id)->firstOrFail()->token);
        $this->assertSame('secret-proxmox', Setting::current()['proxmox']['tokenSecret']);
        $this->assertFalse($app->fresh()->auto_deploy);
        $this->assertNull($app->fresh()->webhook_secret_hash);
    }
}
