<?php

namespace Tests\Feature;

use App\Jobs\ConnectCoolifyServer;
use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\GitlabAccount;
use App\Models\LocalGroup;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\StackRoute;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\AnsibleRunner;
use App\Services\AutomaticSshAccess;
use App\Services\CoolifyClient;
use App\Services\CoolifyIntegration;
use App\Services\Identity;
use App\Services\StackSafety;
use App\Services\StackVolumes;
use App\Services\Target;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CoolifyIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Setting::saveCurrent([...Setting::current(), 'gitlabUrl' => 'https://gitlab.example.test',
            'coolify' => ['enabled' => true, 'token' => 'coolify-private-fixture', 'installation' => str_repeat('a', 64)]]);
    }

    private function actor(string $role = 'viewer', array $groups = []): User
    {
        return User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'groups' => $groups,
            'managed_locally' => true, 'local_login_enabled' => true, 'is_active' => true]);
    }

    private function server(): ManagedServer
    {
        return ManagedServer::create(['name' => 'test-host', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'ansible_ready' => true,
            'groups' => [], 'subjects' => [], 'coolify' => ['state' => 'ready', 'uuid' => 'server-fixture', 'project' => 'project-fixture',
                'host' => '192.0.2.20', 'origin' => app(CoolifyClient::class)->origin(), 'environment' => 'test']]);
    }

    private function stack(User $owner, ?ManagedServer $server = null, int $port = 20080): Application
    {
        $server ??= $this->server();

        return Application::create(['user_id' => $owner->id, 'server_id' => $server->id, 'slug' => 'stack-'.Str::lower(Str::random(8)),
            'project' => 42, 'port' => $port, 'container_port' => 8080, 'engine' => 'coolify',
            'provider_data' => ['stage' => 'new', 'origin' => app(CoolifyClient::class)->origin(), 'branch' => 'main', 'buildPack' => 'dockerfile', 'path' => '/Dockerfile', 'access' => []]]);
    }

    public function test_only_super_users_see_eligible_vms_that_need_coolify_setup(): void
    {
        $admin = $this->actor('admin');
        $server = $this->server();
        $server->update(['coolify' => null]);
        VmProvision::create(['server_id' => $server->id, 'user_id' => $admin->id, 'vmid' => 103,
            'cluster_key' => str_repeat('c', 64), 'state' => 'succeeded', 'stage' => 'ready',
            'plan' => ['name' => 'test-host', 'node' => 'pve']]);
        $unmanaged = $this->server();
        $unmanaged->update(['coolify' => null]);

        $this->actingAs($admin)->getJson('/api/stack-options')->assertOk()
            ->assertJsonCount(0, 'servers')
            ->assertJsonCount(1, 'deploymentSetup.servers')
            ->assertJsonPath('deploymentSetup.servers.0.id', $server->id)
            ->assertJsonPath('deploymentSetup.servers.0.state', 'unlinked');
        $this->actingAs($this->actor())->getJson('/api/stack-options')->assertOk()
            ->assertJsonPath('deploymentSetup', null);
    }

    public function test_repository_discovery_assesses_existing_files_at_the_resolved_commit(): void
    {
        $admin = $this->actor('admin');
        $server = $this->server();
        $sha = str_repeat('d', 40);
        $base = 'https://api.github.com/repos/example/project';
        config(['olympra.stack_python' => getenv('OLYMPRA_TEST_PYTHON') ?: '/usr/bin/python3']);
        Http::fake([
            $base => Http::response(['id' => 42, 'full_name' => 'example/project']),
            $base.'/commits/main' => Http::response(['sha' => $sha]),
            $base.'/contents?ref='.$sha => Http::sequence()
                ->push([
                    ['name' => 'compose.desktop.yaml', 'type' => 'file'],
                    ['name' => 'compose.yaml', 'type' => 'file'],
                ])
                ->push([['name' => 'compose.desktop.yaml', 'type' => 'file']]),
            $base.'/contents/compose.yaml?ref='.$sha => Http::response([
                'type' => 'file', 'encoding' => 'base64',
                'content' => base64_encode("services:\n  app:\n    image: nginx:alpine\n    mem_limit: 512m\n    memswap_limit: 512m\n    cpus: 1\n    pids_limit: 128\n"),
            ]),
            $base.'/contents/compose.desktop.yaml?ref='.$sha => Http::response([
                'type' => 'file', 'encoding' => 'base64',
                'content' => base64_encode("services:\n  app:\n    image: nginx:alpine\n    network_mode: host\n"),
            ]),
        ]);

        $payload = [
            'serverId' => $server->id, 'repositoryUrl' => 'https://github.com/example/project.git',
            'repositoryToken' => 'fixture_token', 'branch' => 'main', 'buildPack' => 'dockerfile',
            'path' => '/Dockerfile', 'containerPort' => 8080,
        ];
        $result = $this->actingAs($admin)->postJson('/api/stacks/repository-files', $payload)
            ->assertOk()->assertJsonCount(2, 'files')->assertJsonPath('recommendedPath', '/compose.yaml')
            ->assertJsonPath('files.0.path', '/compose.yaml')
            ->assertJsonPath('files.0.validationError', null)
            ->assertJsonPath('files.1.path', '/compose.desktop.yaml');
        $this->assertStringContainsString('niet-ondersteunde service-opties', $result->json('files.1.validationError'));
        $this->postJson('/api/stacks/repository-files', $payload)
            ->assertOk()->assertJsonPath('recommendedPath', null)->assertJsonPath('files.0.path', '/compose.desktop.yaml');
        $this->assertDatabaseCount('applications', 0);
    }

    public function test_repository_preview_reads_compose_profiles_and_anchors_without_approving_the_file(): void
    {
        $admin = $this->actor('admin');
        $server = $this->server();
        $sha = str_repeat('d', 40);
        $base = 'https://api.github.com/repos/example/project';
        config(['olympra.stack_python' => getenv('OLYMPRA_TEST_PYTHON') ?: '/usr/bin/python3']);
        $compose = <<<'YAML'
services:
  app: &dashboard
    image: nginx:alpine
    ports: ['${OLYMPRA_PORT}:8788']
    environment:
      AGENTOS_ORIGIN: '${AGENTOS_ORIGIN:-http://127.0.0.1:8788}'
  worker:
    <<: *dashboard
    profiles: [pilot]
    ports: []
YAML;
        Http::fake([
            $base => Http::response(['id' => 42, 'full_name' => 'example/project']),
            $base.'/commits/main' => Http::response(['sha' => $sha]),
            $base.'/contents/compose.agentos.yaml?ref='.$sha => Http::response([
                'type' => 'file', 'encoding' => 'base64', 'content' => base64_encode($compose),
            ]),
        ]);
        $payload = ['serverId' => $server->id, 'repositoryUrl' => 'https://github.com/example/project.git',
            'repositoryToken' => 'fixture_token', 'branch' => 'main', 'buildPack' => 'dockercompose',
            'path' => '/compose.agentos.yaml', 'containerPort' => 8788];

        $result = $this->actingAs($admin)->postJson('/api/stacks/repository-preview', $payload)
            ->assertOk()->assertJsonPath('composeProfiles.0.name', 'pilot')->assertJsonPath('composeProfiles.0.services.0', 'worker')
            ->assertJsonPath('services.1.active', false)->assertJsonPath('containerPorts.0', 8788)->assertJsonPath('agentosOrigin', true);
        $this->assertStringContainsString('anchors', $result->json('validationError'));
        $this->postJson('/api/stacks/repository-preview', [...$payload, 'composeProfiles' => ['pilot']])
            ->assertOk()->assertJsonPath('services.1.active', true);
        $this->postJson('/api/stacks/repository-preview', [...$payload, 'composeProfiles' => ['unknown']])
            ->assertUnprocessable();
    }

    public function test_self_service_requires_admin_opt_in_and_vm_access(): void
    {
        $server = $this->server();
        $viewer = $this->actor('viewer', ['team-a']);
        $server->update(['groups' => ['team-a']]);
        $path = '/api/servers/'.$server->id.'/coolify/self-service';

        $this->actingAs($viewer)->getJson('/api/stack-options')->assertOk()->assertJsonCount(0, 'servers');
        $this->putJson($path, ['enabled' => true])->assertForbidden();
        $this->actingAs($this->actor('admin'))->putJson($path, ['enabled' => true])->assertOk();

        $this->actingAs($viewer)->getJson('/api/stack-options')->assertOk()->assertJsonPath('servers.0.id', $server->id);
        $this->assertFalse($server->fresh()->manageableBy($viewer));
        $this->actingAs($this->actor())->getJson('/api/stack-options')->assertOk()->assertJsonCount(0, 'servers');

        $this->actingAs($this->actor('admin'))->putJson($path, ['enabled' => false])->assertOk();
        $this->actingAs($viewer)->getJson('/api/stack-options')->assertOk()->assertJsonCount(0, 'servers');
    }

    public function test_stack_access_does_not_grant_host_access_or_access_to_another_stack(): void
    {
        $owner = $this->actor();
        $other = $this->actor();
        $own = $this->stack($owner);
        $foreign = $this->stack($other);
        $this->actingAs($owner)->getJson('/api/stacks')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $own->id);
        $this->getJson('/api/stacks/'.$own->id)->assertOk()->assertJsonPath('canOpenServer', false);
        $this->getJson('/api/stacks/'.$foreign->id)->assertNotFound();
        $this->postJson('/api/stacks/'.$foreign->id.'/actions', ['action' => 'stop'])->assertNotFound();
        $this->getJson('/api/stacks/'.$foreign->id.'/logs')->assertNotFound();
        $this->putJson('/api/stacks/'.$foreign->id.'/environment', ['variables' => []])->assertNotFound();
        $this->assertFalse(ManagedServer::find($own->server_id)->visibleTo($owner));
        $this->assertSame([], app(AutomaticSshAccess::class)->grants(ManagedServer::find($own->server_id)));

        $server = ManagedServer::findOrFail($own->server_id);
        $server->update(['subjects' => [$owner->subject]]);
        $this->stack($other, $server, 20081);
        $this->getJson('/api/servers/'.$server->id)->assertOk()
            ->assertJsonCount(1, 'apps')->assertJsonPath('apps.0.id', $own->id)
            ->assertJsonPath('apps.0.status', 'not-deployed');
        $this->getJson('/api/stacks/'.$own->id)->assertOk()
            ->assertJsonPath('serverId', $server->id)->assertJsonPath('canOpenServer', true);
        Http::assertNothingSent();
    }

    public function test_host_operator_needs_a_stack_grant_even_on_a_managed_server(): void
    {
        $operator = $this->actor('operator', ['ops']);
        $server = $this->server();
        $server->update(['subjects' => [$operator->subject]]);
        $this->assertTrue($server->manageableBy($operator));
        $own = $this->stack($operator, $server);
        $other = $this->stack($this->actor(), $server, 20081);
        $url = '/api/stacks/'.$other->id;
        $this->actingAs($operator)->getJson('/api/stacks')->assertJsonCount(1)->assertJsonPath('0.id', $own->id);
        $this->getJson('/api/servers/'.$server->id)->assertJsonCount(1, 'apps')->assertJsonPath('apps.0.id', $own->id);
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'/logs')->assertNotFound();
        $this->postJson($url.'/actions', ['action' => 'start'])->assertNotFound();
        $other->update(['provider_data' => [...$other->provider_data, 'access' => [$operator->id => 'view']]]);
        $this->getJson($url)->assertOk()->assertJsonPath('canManage', false);
        $this->postJson($url.'/actions', ['action' => 'stop'])->assertNotFound();
        $other->update(['provider_data' => [...$other->provider_data, 'groupAccess' => ['ops' => 'manage']]]);
        $this->getJson($url)->assertJsonPath('canManage', true);
        $this->actingAs($this->actor('admin'))->getJson('/api/stacks')->assertJsonCount(2);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    #[TestWith(['compose'])]
    #[TestWith(['image'])]
    public function test_direct_stack_manager_can_queue_actions_but_revocation_stops_execution(string $source): void
    {
        $admin = $this->actor('admin');
        $manager = $this->actor();
        $app = $this->stack($admin);
        $app->update(['provider_data' => [...$app->provider_data, 'source' => $source]]);
        $url = '/api/stacks/'.$app->id;
        $this->actingAs($admin)->putJson($url.'/access', ['access' => [['userId' => $manager->id, 'role' => 'manage']]])->assertOk();
        $this->actingAs($manager)->postJson($url.'/actions', ['action' => 'restart'])->assertAccepted();
        $this->putJson($url.'/access', ['access' => []])->assertForbidden();
        $this->actingAs($admin)->putJson($url.'/access', ['access' => []])->assertOk();
        $this->actingAs($manager)->getJson($url)->assertNotFound();
        $job = Deployment::where('application_id', $app->id)->sole();
        (new RunDeployment($job->id))->handle(app(Target::class), app(Identity::class));
        $this->assertSame('failed', $job->fresh()->state);
        Http::assertNothingSent();
    }

    public function test_direct_manager_operates_only_the_verified_coolify_service(): void
    {
        $manager = $this->actor();
        $app = $this->stack($this->actor());
        $app->update(['provider_uuid' => 'assigned-service', 'provider_data' => [...$app->provider_data,
            'source' => 'compose', 'stage' => 'ready', 'access' => [$manager->id => 'manage']]]);
        Http::fake([
            '*/servers/server-fixture' => Http::response(['ip' => '192.0.2.20', 'user' => 'olympra-coolify',
                'settings' => ['is_reachable' => true, 'is_usable' => true]]),
            '*/services/assigned-service' => Http::response(['description' => 'Olympra managed '.$app->id,
                'destination' => ['server' => ['uuid' => 'server-fixture']]]),
            '*/services/assigned-service/stop?docker_cleanup=false' => Http::response([]),
        ]);
        $this->actingAs($manager)->postJson('/api/stacks/'.$app->id.'/actions', ['action' => 'stop'])->assertAccepted();
        $job = Deployment::where('application_id', $app->id)->sole();
        (new RunDeployment($job->id))->handle(app(Target::class), app(Identity::class));
        $this->assertSame('succeeded', $job->fresh()->state);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/services/assigned-service/stop?docker_cleanup=false'));
    }

    public function test_super_user_can_assign_view_and_manage_without_server_or_linux_rights(): void
    {
        $admin = $this->actor('admin');
        $owner = $this->actor();
        $viewer = $this->actor();
        $manager = $this->actor();
        $app = $this->stack($owner);
        $this->actingAs($admin)->putJson('/api/stacks/'.$app->id.'/access', ['access' => [['userId' => $viewer->id, 'role' => 'view'], ['userId' => $manager->id, 'role' => 'manage']]])->assertOk();
        $this->actingAs($viewer)->getJson('/api/stacks/'.$app->id)->assertOk()->assertJsonPath('canManage', false)->assertJsonPath('access', null);
        $this->postJson('/api/stacks/'.$app->id.'/actions', ['action' => 'stop'])->assertNotFound();
        $this->getJson('/api/stacks/'.$app->id.'/logs')->assertNotFound();
        $this->actingAs($manager)->postJson('/api/stacks/'.$app->id.'/actions', ['action' => 'stop'])->assertAccepted();
        $this->putJson('/api/stacks/'.$app->id.'/access', ['access' => []])->assertForbidden();
        Queue::assertPushed(RunDeployment::class);
        $this->assertFalse(ManagedServer::find($app->server_id)->visibleTo($manager));
        Http::assertNothingSent();
    }

    public function test_group_grants_are_scoped_and_revoked_on_removal(): void
    {
        LocalGroup::create(['name' => 'testers', 'description' => 'Test']);
        $member = $this->actor('viewer', ['testers']);
        $app = $this->stack($this->actor());
        $this->actingAs($this->actor('admin'))->putJson('/api/stacks/'.$app->id.'/access', ['access' => [], 'groups' => [['name' => 'testers', 'role' => 'manage']]])->assertOk();
        $this->assertTrue($app->fresh()->manageableBy($member));
        $member->update(['groups' => []]);
        $this->assertFalse($app->fresh()->visibleTo($member->fresh()));
    }

    public function test_recreating_a_deleted_group_does_not_restore_old_stack_rights(): void
    {
        $group = LocalGroup::create(['name' => 'retired-team', 'description' => 'Test']);
        $admin = $this->actor('admin');
        $app = $this->stack($this->actor());
        $app->update(['provider_data' => [...$app->provider_data, 'groupAccess' => ['retired-team' => 'manage', 'another-team' => 'view']]]);
        $this->actingAs($admin)->deleteJson('/api/groups/'.$group->id)->assertOk();
        $this->assertSame(['another-team' => 'view'], $app->fresh()->provider_data['groupAccess']);
        $app->refresh()->update(['provider_data' => [...$app->provider_data, 'groupAccess' => ['retired-team' => 'manage', 'another-team' => 'view']]]);
        $this->postJson('/api/groups', ['name' => 'retired-team', 'description' => 'New'])->assertCreated();
        $this->assertSame(['another-team' => 'view'], $app->fresh()->provider_data['groupAccess']);
        $this->actingAs($this->actor('viewer', ['retired-team']))->getJson('/api/stacks/'.$app->id)->assertNotFound();
    }

    public function test_an_empty_owned_coolify_host_can_be_unlinked_without_forced_deletion(): void
    {
        $server = $this->server();
        $server->update(['coolify' => [...$server->coolify, 'key' => 'key-fixture']]);
        $owned = 'Olympra managed '.$server->id;
        $resources = [['uuid' => 'retained-app']];
        $remote = [
            '/servers/server-fixture' => ['uuid' => 'server-fixture', 'description' => $owned, 'ip' => $server->host, 'user' => 'olympra-coolify'],
            '/projects/project-fixture' => ['uuid' => 'project-fixture', 'description' => $owned],
            '/security/keys/key-fixture' => ['uuid' => 'key-fixture', 'name' => 'Olympra VM '.$server->id],
        ];
        Http::fake(function (Request $request) use (&$remote, &$resources) {
            $path = substr(parse_url($request->url(), PHP_URL_PATH), strlen('/api/v1'));
            if ($path === '/servers/server-fixture/resources') {
                return Http::response($resources);
            }
            if ($request->method() === 'DELETE') {
                if ($path === '/servers/server-fixture') {
                    parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $params);
                    $this->assertSame(['force' => 'false', 'delete_from_provider' => 'false', 'remove_ssh_key' => 'true'], $params);
                }
                unset($remote[$path]);

                return Http::response(['message' => 'Deleted']);
            }

            return isset($remote[$path]) ? Http::response($remote[$path]) : Http::response([], 404);
        });
        $path = '/api/servers/'.$server->id.'/coolify';
        $this->actingAs($this->actor('admin'))->deleteJson($path, ['confirm' => true])->assertConflict();
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
        $resources = [];
        $this->deleteJson($path, ['confirm' => true])->assertOk()->assertJsonPath('state', 'unlinked');
        $this->assertSame(['/security/keys/key-fixture'], array_keys($remote));
        $this->assertNull($server->fresh()->coolify);
    }

    public function test_only_an_explicit_super_user_confirmation_can_queue_vm_setup(): void
    {
        $server = $this->server();
        $server->update(['coolify' => null]);
        $admin = $this->actor('admin');
        VmProvision::create(['server_id' => $server->id, 'user_id' => $admin->id, 'vmid' => 103, 'cluster_key' => str_repeat('c', 64), 'state' => 'succeeded', 'stage' => 'ready', 'plan' => ['name' => 'test-host', 'node' => 'pve']]);
        $this->actingAs($this->actor('operator'))->postJson('/api/servers/'.$server->id.'/coolify', ['confirm' => true, 'environment' => 'test'])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/servers/'.$server->id.'/coolify', ['environment' => 'test'])->assertUnprocessable();
        $this->postJson('/api/servers/'.$server->id.'/coolify', ['confirm' => true, 'environment' => 'test'])->assertAccepted();
        Queue::assertPushed(ConnectCoolifyServer::class, fn ($job) => $job->serverId === $server->id && $job->actorId === $admin->id);
        $this->postJson('/api/servers/'.$server->id.'/coolify', ['confirm' => true, 'environment' => 'productie'])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_revoking_super_user_before_connection_prevents_ansible_execution(): void
    {
        $server = $this->server();
        $server->update(['coolify' => [...$server->coolify, 'state' => 'queued']]);
        $admin = $this->actor('operator');
        $this->mock(AnsibleRunner::class)->shouldNotReceive('run');
        (new ConnectCoolifyServer($server->id, $admin->id))->handle(app(CoolifyIntegration::class));
        $this->assertSame('failed', $server->fresh()->coolify['state']);
        Http::assertNothingSent();
    }

    public function test_settings_do_not_expose_tokens_and_disabled_or_changed_installations_fail_closed(): void
    {
        $this->actingAs($this->actor('admin'))->getJson('/api/coolify/settings')->assertOk()->assertJsonPath('configured', true)->assertJsonMissing(['token' => 'coolify-private-fixture']);
        $this->assertStringNotContainsString('coolify-private-fixture', $this->getJson('/api/settings')->assertOk()->getContent());
        $this->postJson('/api/coolify/settings', ['enabled' => false])->assertOk();
        $this->postJson('/api/coolify/test')->assertUnprocessable();
        $app = $this->stack($this->actor());
        $this->assertStringNotContainsString('server-fixture', ManagedServer::find($app->server_id)->toJson());
        $this->assertStringNotContainsString('main', DB::table('applications')->where('id', $app->id)->value('provider_data'));
        $this->assertStringNotContainsString('coolify-private-fixture', DB::table('settings')->value('value'));
        Http::assertNothingSent();
    }

    public function test_worker_rechecks_stack_permission_after_a_queued_action_is_revoked(): void
    {
        $manager = $this->actor();
        $app = $this->stack($this->actor());
        $app->update(['provider_data' => [...$app->provider_data, 'access' => [(string) $manager->id => 'manage']]]);
        $job = Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $manager->id, 'action' => 'coolify:stop', 'state' => 'queued']);
        $app->update(['provider_data' => [...$app->provider_data, 'access' => []]]);
        (new RunDeployment($job->id))->handle(app(Target::class), app(Identity::class));
        $this->assertSame('failed', $job->fresh()->state);
        Http::assertNothingSent();
    }

    public function test_container_prefix_requires_a_manageable_idle_dockerfile_stack(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $url = '/api/stacks/'.$app->id.'/container-prefix';

        $this->actingAs($this->actor())->putJson($url, ['containerPrefix' => 'foreign'])->assertNotFound();
        $this->actingAs($owner)->putJson($url, ['containerPrefix' => 'agentos-'])->assertUnprocessable();
        $this->putJson($url, ['containerPrefix' => 'agentos-web'])->assertOk()->assertJsonPath('containerPrefix', 'agentos-web');
        $this->getJson('/api/stacks/'.$app->id)->assertOk()->assertJsonPath('containerPrefix', 'agentos-web');
        $this->putJson($url, ['containerPrefix' => null])->assertOk()->assertJsonPath('containerPrefix', null);

        Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id,
            'action' => 'deploy', 'state' => 'queued']);
        $this->putJson($url, ['containerPrefix' => 'new-prefix'])->assertConflict();
        $this->assertNull($app->fresh()->provider_data['containerPrefix']);
        $app->update(['provider_data' => [...$app->fresh()->provider_data, 'buildPack' => 'dockercompose']]);
        $this->putJson($url, ['containerPrefix' => 'new-prefix'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    #[TestWith(['gitlab', 'agentos', 'v1.4.2', 'agentos-v1-4-2'])]
    #[TestWith(['github', 'agentos', 'v1.4.2', 'agentos-v1-4-2'])]
    #[TestWith(['gitlab', 'agentos', null, 'agentos-dddddddddddd'])]
    #[TestWith(['gitlab', null, null, null])]
    public function test_dockerfile_deployment_sets_the_container_name_from_the_exact_commit_tag(string $provider, ?string $prefix, ?string $tag, ?string $expected): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $app->update(['provider_uuid' => 'application-fixture']);
        $sha = str_repeat('d', 40);
        $otherSha = str_repeat('e', 40);
        if ($provider === 'github') {
            $app->update(['provider_data' => [...$app->provider_data, 'repositoryProvider' => 'github',
                'repository' => 'example/project', 'repositoryToken' => 'github-fixture']]);
        }
        GitlabAccount::create(['user_id' => $owner->id, 'base' => 'https://gitlab.example.test', 'token' => 'personal-fixture', 'username' => 'owner']);
        $this->actingAs($owner)->putJson('/api/stacks/'.$app->id.'/container-prefix', ['containerPrefix' => $prefix])->assertOk();
        $this->mock(StackSafety::class)->shouldReceive('verify')->once()->andReturn(['images' => []]);
        Http::fake([
            '*/repository/commits/*' => Http::response(['id' => $sha]),
            '*/repository/tags?*' => Http::response(array_values(array_filter([
                ['name' => 'v9.0.0', 'commit' => ['id' => $otherSha]],
                $tag === null ? null : ['name' => $tag, 'commit' => ['id' => $sha]],
            ]))),
            'https://api.github.com/repos/example/project' => Http::response(['id' => $app->project, 'full_name' => 'example/project']),
            'https://api.github.com/repos/example/project/commits/*' => Http::response(['sha' => $sha]),
            'https://api.github.com/repos/example/project/tags?*' => Http::response([
                ['name' => 'v9.0.0', 'commit' => ['sha' => $otherSha]],
                ['name' => $tag, 'commit' => ['sha' => $sha]],
            ]),
            '*/servers/server-fixture' => Http::response(['uuid' => 'server-fixture', 'ip' => '192.0.2.20', 'user' => 'olympra-coolify',
                'settings' => ['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]]),
            '*/applications/application-fixture/envs/bulk' => Http::response([]),
            '*/applications/application-fixture' => Http::response(['description' => 'Olympra managed '.$app->id, 'destination' => ['server' => ['uuid' => 'server-fixture']]]),
            '*/api/v1/deploy' => Http::response(['deployments' => [['deployment_uuid' => 'deployment-fixture']]]),
        ]);
        $job = Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id,
            'action' => 'deploy', 'sha' => $sha, 'state' => 'queued']);

        (new RunDeployment($job->id))->handle(app(Target::class), app(Identity::class));

        $this->assertSame('submitted', $job->fresh()->state);
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && str_ends_with($request->url(), '/applications/application-fixture')
            && array_key_exists('custom_internal_name', $request->data())
            && $request->data()['custom_internal_name'] === $expected
            && $request->data()['is_consistent_container_name_enabled'] === ($expected !== null)
            && array_key_exists('custom_container_name_prefix', $request->data())
            && $request->data()['custom_container_name_prefix'] === null);
    }

    public function test_deployment_submits_the_verified_commit_and_only_polling_marks_it_succeeded(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $app->update(['provider_uuid' => 'application-fixture',
            'provider_data' => [...$app->provider_data, 'buildPack' => 'dockercompose', 'path' => '/compose.yaml', 'composeProfiles' => ['pilot', 'agents']]]);
        GitlabAccount::create(['user_id' => $owner->id, 'base' => 'https://gitlab.example.test', 'token' => 'personal-fixture', 'username' => 'owner']);
        $sha = str_repeat('d', 40);
        Http::fake(function (Request $request) use ($app, $sha) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_contains($path, '/repository/commits/')) {
                return Http::response(['id' => $sha]);
            }
            if ($path === '/api/v1/servers/server-fixture') {
                return Http::response(['uuid' => 'server-fixture', 'ip' => '192.0.2.20', 'user' => 'olympra-coolify', 'settings' => ['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]]);
            }
            if ($path === '/api/v1/applications/application-fixture' && $request->method() === 'GET') {
                return Http::response(['id' => 1, 'description' => 'Olympra managed '.$app->id, 'destination' => ['server' => ['uuid' => 'server-fixture']]]);
            }
            if ($path === '/api/v1/applications/application-fixture' && $request->method() === 'PATCH') {
                $this->assertSame($sha, $request['git_commit_sha']);

                return Http::response(['uuid' => 'application-fixture']);
            }
            if ($path === '/api/v1/applications/application-fixture/envs/bulk') {
                $this->assertSame('OLYMPRA_PORT', $request['data'][0]['key']);
                $profiles = collect($request['data'])->firstWhere('key', 'COMPOSE_PROFILES');
                $this->assertSame('pilot,agents', $profiles['value']);
                $this->assertTrue($profiles['is_buildtime']);
                $this->assertTrue($profiles['is_runtime']);

                return Http::response([]);
            }
            if ($path === '/api/v1/deploy') {
                $this->assertSame('application-fixture', $request['uuid']);

                return Http::response(['deployments' => [['deployment_uuid' => 'deployment-fixture']]]);
            }
            if ($path === '/api/v1/deployments/deployment-fixture') {
                return Http::response(['deployment_uuid' => 'deployment-fixture', 'application_id' => 1, 'status' => 'finished', 'commit' => $sha]);
            }
            throw new \RuntimeException('Unexpected request: '.$path);
        });
        $images = [['service' => 'app', 'reference' => null]];
        $observed = [['service' => 'app', 'reference' => 'image:tag', 'imageId' => 'sha256:'.str_repeat('d', 64), 'repoDigests' => []]];
        $this->mock(StackVolumes::class)->shouldReceive('observedImages')->once()->andReturn($observed);
        $this->mock(StackSafety::class)->shouldReceive('verify')->once()->withArgs(fn ($candidate, $commit) => $candidate->id === $app->id && $commit === $sha)
            ->andReturn(['ok' => true, 'images' => $images]);
        $job = Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id, 'action' => 'deploy', 'sha' => $sha, 'state' => 'queued']);
        (new RunDeployment($job->id))->handle(app(Target::class), app(Identity::class));
        $this->assertSame('submitted', $job->fresh()->state);
        $this->actingAs($owner)->getJson('/api/stacks')->assertOk()->assertJsonPath('0.declaredImages', []);
        $this->assertSame(1, app(CoolifyIntegration::class)->poll());
        $this->assertSame('succeeded', $job->fresh()->state);
        $this->assertSame($sha, $job->fresh()->result['confirmedCommit']);
        $this->getJson('/api/stacks')->assertOk()->assertJsonPath('0.declaredImages', $images)->assertJsonPath('0.observedImages', $observed);
    }

    public function test_managed_names_preserve_custom_stack_names_and_technical_identity(): void
    {
        $app = $this->stack($this->actor());
        $app->slug = 'mc-actual-budget-abcdef12';
        $this->assertSame('Actual Budget', $app->stackName());
        $app->slug = 'mc-nginx-11223344';
        $this->assertSame('Nginx', $app->stackName());
        $app->slug = 'mc-repository-11223344';
        $this->assertSame($app->slug, $app->stackName());
        $app->provider_data = ['repository' => 'group/subgroup/Planner.git'];
        $this->assertSame('Planner', $app->stackName());
        $app->slug = 'planner-acceptatie';
        $this->assertSame($app->slug, $app->stackName());
    }

    public function test_local_profile_compares_running_services_instead_of_old_release(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $app->update(['slug' => 'mc-repository-315be43f', 'provider_uuid' => 'application-fixture',
            'provider_data' => [...$app->provider_data, 'repositoryProvider' => 'github', 'repository' => 'example/PioneerGrid',
                'localProfile' => true, 'repositoryToken' => 'github-fixture', 'buildPack' => 'dockercompose', 'path' => '/compose.olympra.yaml']]);
        $candidate = str_repeat('b', 40);
        Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id,
            'action' => 'deploy', 'sha' => str_repeat('a', 40), 'state' => 'succeeded']);
        Http::fake([
            '*/servers/server-fixture' => Http::response(['uuid' => 'server-fixture', 'ip' => '192.0.2.20', 'user' => 'olympra-coolify', 'settings' => ['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]]),
            '*/applications/application-fixture' => Http::response(['description' => 'Olympra managed '.$app->id, 'destination' => ['server' => ['uuid' => 'server-fixture']], 'status' => 'running']),
            'https://api.github.com/repos/example/PioneerGrid' => Http::response(['id' => 42, 'full_name' => 'example/PioneerGrid']),
            '*/commits/main' => Http::response(['sha' => $candidate]),
            '*/commits/'.$candidate => Http::response(['sha' => $candidate]),
            '*/tarball/'.$candidate => Http::response('', 302, ['Location' => 'https://codeload.github.com/fixture']),
            'https://codeload.github.com/fixture' => Http::response(gzencode('fixture')),
            '*/contents/compose.olympra.yaml?ref='.$candidate => Http::response([], 404),
        ]);
        $this->actingAs($owner)->getJson('/api/stacks')->assertOk()->assertJsonPath('0.name', 'PioneerGrid')
            ->assertJsonPath('0.slug', 'mc-repository-315be43f');
        $host = $this->mock(\App\Services\LocalProfileHost::class);
        $host->shouldReceive('inspect')->once()->andReturn(['commit' => $candidate, 'ready' => true]);
        $this->getJson('/api/stacks/'.$app->id.'/update-candidate')->assertOk()
            ->assertJsonPath('available', false)->assertJsonPath('localProfile', true)
            ->assertJsonPath('validationError', null)->assertJsonPath('deployed', $candidate);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/contents/'));
        $previous = str_repeat('c', 40);
        $host->shouldReceive('inspect')->twice()->andReturn(['commit' => $previous, 'ready' => false]);
        $base = '/api/stacks/'.$app->id;
        $this->getJson($base.'/update-candidate')->assertOk()->assertJsonPath('available', true)
            ->assertJsonPath('validationError', null)->assertJsonPath('buildRequired', true);
        $payload = ['action' => 'deploy', 'expectedCommit' => $candidate, 'environment' => 'test'];
        $this->postJson($base.'/actions', ['action'=>'deploy'])->assertConflict();
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson($base.'/actions', $payload)->assertAccepted();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RunDeployment::class);
        $job = Deployment::where('application_id', $app->id)->where('state', 'queued')->sole();
        $this->assertSame($previous, $job->result['previous']);
        $host->shouldReceive('build')->once()->with(\Mockery::any(), $candidate, $previous, gzencode('fixture'))->ordered();
        $host->shouldReceive('deploy')->once()->ordered()->with(\Mockery::any(), $candidate, $previous)
            ->andReturn(['provider' => 'local-compose', 'commit' => $candidate]);
        app()->call([new \App\Jobs\RunDeployment($job->id), 'handle']);
        $this->assertSame('succeeded', $job->refresh()->state, json_encode($job->result));
    }

    public function test_managed_stack_has_a_readable_name_and_missing_compose_blocks_only_the_update(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $app->update(['slug' => 'mc-repository-315be43f', 'provider_uuid' => 'application-fixture',
            'provider_data' => [...$app->provider_data, 'repositoryProvider' => 'github', 'repository' => 'example/PioneerGrid',
                'repositoryToken' => 'github-fixture', 'buildPack' => 'dockercompose', 'path' => '/compose.olympra.yaml']]);
        $candidate = str_repeat('b', 40);
        Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id,
            'action' => 'deploy', 'sha' => str_repeat('a', 40), 'state' => 'succeeded']);
        Http::fake([
            '*/servers/server-fixture' => Http::response(['uuid' => 'server-fixture', 'ip' => '192.0.2.20', 'user' => 'olympra-coolify', 'settings' => ['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]]),
            '*/applications/application-fixture' => Http::response(['description' => 'Olympra managed '.$app->id, 'destination' => ['server' => ['uuid' => 'server-fixture']], 'status' => 'running']),
            'https://api.github.com/repos/example/PioneerGrid' => Http::response(['id' => 42, 'full_name' => 'example/PioneerGrid']),
            '*/commits/main' => Http::response(['sha' => $candidate]),
            '*/contents/compose.olympra.yaml?ref='.$candidate => Http::response([], 404),
        ]);
        $this->actingAs($owner)->getJson('/api/stacks')->assertOk()->assertJsonPath('0.name', 'PioneerGrid')
            ->assertJsonPath('0.slug', 'mc-repository-315be43f');
        $result = $this->getJson('/api/stacks/'.$app->id.'/update-candidate')->assertOk()
            ->assertJsonPath('available', true)->assertJsonPath('compose', null)->assertJsonPath('containerStatus', 'running');
        $this->assertStringContainsString('/compose.olympra.yaml', $result->json('validationError'));
        $this->assertStringContainsString('404', $result->json('validationError'));
        $this->assertSame('mc-repository-315be43f', $app->refresh()->slug);
    }

    public function test_github_stack_update_is_pinned_despite_unknown_container_status(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $app->update(['provider_uuid' => 'application-fixture', 'provider_data' => [...$app->provider_data, 'repositoryProvider' => 'github', 'repository' => 'example/project', 'repositoryToken' => 'github-fixture', 'status' => 'unknown', 'statusObservedAt' => now()->subMinutes(10)->toIso8601String()]]);
        $deployed = str_repeat('a', 40);
        $candidate = str_repeat('b', 40);
        Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id,
            'action' => 'deploy', 'sha' => $deployed, 'state' => 'succeeded']);
        Http::fake([
            '*/servers/server-fixture' => Http::response(['uuid' => 'server-fixture', 'ip' => '192.0.2.20', 'user' => 'olympra-coolify', 'settings' => ['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]]),
            '*/applications/application-fixture' => Http::response(['description' => 'Olympra managed '.$app->id, 'destination' => ['server' => ['uuid' => 'server-fixture']], 'status' => 'unrecognized-provider-value']),
            'https://api.github.com/repos/example/project' => Http::response(['id' => 42, 'full_name' => 'example/project']),
            'https://api.github.com/repos/example/project/commits/main' => Http::response(['sha' => $candidate]),
            'https://api.github.com/repos/example/project/contents/Dockerfile?ref='.$candidate => Http::response(['type' => 'file', 'encoding' => 'base64', 'content' => base64_encode("FROM alpine:3.22\n")]),
        ]);
        $base = '/api/stacks/'.$app->id;

        $this->actingAs($owner)->getJson('/api/stacks')->assertOk()->assertJsonPath('0.canCheckRepositoryUpdate', true);
        $this->getJson($base.'/update-candidate')->assertOk()
            ->assertJsonPath('deployed', $deployed)->assertJsonPath('candidate', $candidate)->assertJsonPath('available', true)->assertJsonPath('containerStatus', 'unknown');
        $this->postJson($base.'/actions', ['action' => 'deploy'])->assertConflict();
        $this->postJson($base.'/actions', ['action' => 'deploy', 'expectedCommit' => $deployed, 'environment' => 'test'])->assertConflict();
        $this->postJson($base.'/actions', ['action' => 'deploy', 'expectedCommit' => $candidate, 'environment' => 'productie'])->assertConflict();
        Queue::assertNothingPushed();
        $this->postJson($base.'/actions', ['action' => 'deploy', 'expectedCommit' => $candidate, 'environment' => 'test'])->assertAccepted();
        $this->assertDatabaseHas('deployments', ['application_id' => $app->id, 'sha' => $candidate, 'state' => 'queued']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/applications/application-fixture'));
    }

    public function test_repository_update_rejects_a_different_provider_application_even_with_a_recent_running_cache(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $app->update(['provider_uuid' => 'application-fixture', 'provider_data' => [...$app->provider_data, 'status' => 'running:healthy', 'statusObservedAt' => now()->toIso8601String()]]);
        Http::fake([
            '*/servers/server-fixture' => Http::response(['uuid' => 'server-fixture', 'ip' => '192.0.2.20', 'user' => 'olympra-coolify', 'settings' => ['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]]),
            '*/applications/application-fixture' => Http::response(['description' => 'Andere applicatie', 'destination' => ['server' => ['uuid' => 'server-fixture']], 'status' => 'running:healthy']),
        ]);
        $this->actingAs($owner)->getJson('/api/stacks/'.$app->id.'/update-candidate')->assertConflict()->assertJsonPath('message', 'De applicatie is buiten Olympra verplaatst.');
    }

    public function test_open_stack_windows_lose_management_on_downgrade(): void
    {
        $owner = $this->actor();
        $user = $this->actor();
        $app = $this->stack($owner);
        $url = '/api/stacks/'.$app->id;
        $check = $url.'/management-check';
        $app->update(['provider_data' => [...$app->provider_data, 'access' => [$user->id => 'manage']]]);
        $this->actingAs($user)->getJson($check)->assertOk()->assertExactJson(['allowed' => true])
            ->assertHeader('X-RateLimit-Limit', '900')->assertHeader('Cache-Control', 'no-store, private');
        $app->update(['provider_data' => [...$app->provider_data, 'access' => [$user->id => 'view']]]);
        $this->getJson($check)->assertNotFound();
        $this->getJson($url)->assertOk()->assertJsonPath('canManage', false);
        $this->postJson($url.'/terminal/'.str_repeat('a', 48))->assertNotFound();
        $this->postJson($url.'/code', ['service' => 'web'])->assertNotFound();
        $this->getJson($url.'/logs')->assertNotFound();
        $app->update(['provider_data' => [...$app->provider_data, 'access' => []]]);
        $this->getJson($check)->assertNotFound();
        $this->actingAs($owner)->getJson($check)->assertOk();
        Http::assertNothingSent();
    }

    public function test_terminal_rechecks_management_and_never_accepts_a_client_supplied_target(): void
    {
        $owner = $this->actor();
        $viewer = $this->actor();
        $app = $this->stack($owner);
        $app->update(['provider_uuid' => 'svc', 'provider_data' => [...$app->provider_data, 'source' => 'compose',
            'access' => [$viewer->id => 'view']]]);
        $url = '/api/stacks/'.$app->id.'/terminal';
        $code = '/api/stacks/'.$app->id.'/code';
        $this->actingAs($viewer)->postJson($code, ['service' => 'web'])->assertNotFound();
        foreach (['/etc/passwd', '../app.js', '.env', 'src/../main.ts', "src\0file", 'a//b', 'app;id'] as $path) {
            $this->actingAs($owner)->postJson($code, ['service' => 'web', 'path' => $path])->assertUnprocessable();
        }
        $channel = $url.'/'.str_repeat('a', 48);
        $this->actingAs($viewer)->postJson($url, ['service' => 'web'])->assertNotFound();
        $this->postJson($channel)->assertNotFound();
        $app->update(['provider_data' => [...$app->provider_data, 'access' => [$viewer->id => 'manage']]]);
        $this->postJson($channel)->assertStatus(410);
        $this->postJson($channel, ['input' => ['bad']])->assertUnprocessable();
        $this->postJson($url, ['service' => 'web other'])->assertUnprocessable();
        Http::assertNothingSent();
        Http::fake([
            '*/servers/server-fixture' => Http::response(['ip' => '192.0.2.20', 'user' => 'olympra-coolify',
                'settings' => ['is_reachable' => true, 'is_usable' => true]]),
            '*/services/svc' => Http::response(['description' => 'Olympra managed '.$app->id,
                'destination' => ['server' => ['uuid' => 'server-fixture']], 'applications' => [['name' => 'web']]]),
        ]);
        $this->postJson($url, ['service' => 'foreign'])->assertUnprocessable();
        $this->postJson($code, ['service' => 'foreign'])->assertUnprocessable();
        $app->update(['provider_data' => [...$app->provider_data, 'access' => []]]);
        $this->postJson($channel, ['input' => base64_encode('id')])->assertNotFound();
        $this->postJson($code, ['service' => 'web', 'path' => 'src/main.ts'])->assertNotFound();
    }

    public function test_container_logs_require_management_and_a_service_of_the_verified_stack(): void
    {
        $owner = $this->actor();
        $viewer = $this->actor();
        $app = $this->stack($owner);
        $app->update(['provider_uuid' => 'svc', 'provider_data' => [...$app->provider_data,
            'source' => 'compose', 'access' => [(string) $viewer->id => 'view'],
            'composeSecrets' => ['DB_PASSWORD' => 'fixture-password']]]);
        $url = '/api/stacks/'.$app->id.'/logs';
        $this->actingAs($viewer)->getJson($url.'?service=db')->assertNotFound();
        Http::assertNothingSent();
        Http::fake([
            '*/servers/server-fixture' => Http::response(['ip' => '192.0.2.20', 'user' => 'olympra-coolify',
                'settings' => ['is_reachable' => true, 'is_usable' => true]]),
            '*/services/svc' => Http::response(['description' => 'Olympra managed '.$app->id,
                'destination' => ['server' => ['uuid' => 'server-fixture']],
                'applications' => [['name' => 'web']], 'databases' => [['name' => 'db']]]),
            '*/services/svc/logs*' => Http::response(['logs' => 'ok fixture-password coolify-private-fixture']),
        ]);
        $this->actingAs($owner)->getJson($url.'?service=foreign')->assertUnprocessable();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/logs'));
        foreach (['web', 'db'] as $name) {
            $this->getJson($url.'?service='.$name)->assertOk()->assertJsonPath('logs', 'ok [afgeschermd] [afgeschermd]');
            Http::assertSent(fn (Request $request) => str_contains($request->url(), '/services/svc/logs?')
                && $request['sub_service_name'] === $name && (int) $request['lines'] === 100);
        }
    }

    public function test_deployment_logs_return_readable_redacted_entries_without_hidden_commands(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $app->update(['provider_data' => [...$app->provider_data, 'repositoryToken' => 'secret-fixture']]);
        $job = Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id,
            'action' => 'deploy', 'sha' => str_repeat('a', 40), 'state' => 'succeeded',
            'result' => ['deployment' => 'deployment-fixture', 'origin' => app(CoolifyClient::class)->origin()]]);
        Http::fake(['*/deployments/deployment-fixture' => Http::response(['logs' => json_encode([
            ['command' => 'internal-command-fixture', 'output' => 'internal-output-fixture', 'hidden' => true, 'type' => 'stdout'],
            ['command' => null, 'output' => 'Build complete', 'hidden' => false, 'type' => 'stdout', 'timestamp' => '2026-12-06T15:35:32Z'],
            ['command' => 'another-command-fixture', 'output' => "Failure: secret\x1b[0m-fixture", 'hidden' => false, 'type' => 'stderr'],
        ])])]);
        $response = $this->actingAs($owner)->getJson('/api/stacks/'.$app->id.'/jobs/'.$job->id.'/logs')
            ->assertOk()->assertJsonPath('state', 'succeeded')->assertJsonPath('commit', $job->sha)
            ->assertJsonCount(2, 'entries')->assertJsonPath('entries.0.message', 'Build complete')
            ->assertJsonPath('entries.1.message', 'Failure: [afgeschermd]')->assertJsonPath('entries.1.level', 'error');
        foreach (['internal-command-fixture', 'internal-output-fixture', 'another-command-fixture', 'secret-fixture'] as $unwanted) {
            $this->assertStringNotContainsString($unwanted, $response->getContent());
        }
    }

    public function test_deployment_logs_keep_plain_text_prefix_and_local_failure_when_history_is_missing(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        $job = Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id,
            'action' => 'deploy', 'sha' => str_repeat('a', 40), 'state' => 'unconfirmed',
            'result' => ['deployment' => 'deployment-fixture', 'origin' => app(CoolifyClient::class)->origin(), 'error' => 'Coolify bevestigt deze taak niet.']]);
        Http::fake(['*/deployments/deployment-fixture' => Http::sequence()
            ->push(['logs' => '[INFO] Build complete'])
            ->pushStatus(404)]);
        $url = '/api/stacks/'.$app->id.'/jobs/'.$job->id.'/logs';

        $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('entries.0.message', '[INFO] Build complete');
        $this->getJson($url)->assertOk()->assertJsonPath('state', 'unconfirmed')
            ->assertJsonPath('commit', $job->sha)->assertJsonPath('entries.0.message', 'Coolify bevestigt deze taak niet.')
            ->assertJsonPath('entries.0.level', 'error');
    }

    public function test_coolify_finished_status_cannot_confirm_a_different_commit(): void
    {
        $actor = $this->actor('admin');
        $app = $this->stack($actor);
        $app->update(['provider_uuid' => 'application-fixture']);
        $job = Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $actor->id,
            'action' => 'deploy', 'sha' => str_repeat('a', 40), 'state' => 'submitted',
            'result' => ['deployment' => 'deployment-fixture', 'origin' => app(CoolifyClient::class)->origin()]]);
        Http::fake([
            '*/servers/server-fixture' => Http::response(['uuid' => 'server-fixture', 'ip' => '192.0.2.20', 'user' => 'olympra-coolify',
                'settings' => ['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]]),
            '*/applications/application-fixture' => Http::response(['id' => 1, 'description' => 'Olympra managed '.$app->id,
                'destination' => ['server' => ['uuid' => 'server-fixture']]]),
            '*/deployments/deployment-fixture' => Http::response(['deployment_uuid' => 'deployment-fixture',
                'application_id' => 1, 'status' => 'finished', 'commit' => str_repeat('b', 40)]),
        ]);

        $this->assertSame(1, app(CoolifyIntegration::class)->poll());
        $this->assertSame('unconfirmed', $job->fresh()->state);
        $this->assertArrayNotHasKey('confirmedCommit', $job->fresh()->result);
    }

    public function test_missing_coolify_history_no_longer_leaves_a_deployment_submitted(): void
    {
        $actor = $this->actor('admin');
        $app = $this->stack($actor);
        $job = Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $actor->id,
            'action' => 'deploy', 'state' => 'submitted', 'result' => ['deployment' => 'gone', 'origin' => app(CoolifyClient::class)->origin(), 'submittedAt' => now()->subMinutes(3)->toIso8601String()]]);
        Http::fake(['*/deployments/gone' => Http::response([], 404)]);
        $this->assertSame(1, app(CoolifyIntegration::class)->poll());
        $this->assertSame('unconfirmed', $job->fresh()->state);
        $this->assertSame('missing', $job->fresh()->result['status']);
    }

    public function test_first_deployment_creates_a_read_only_repository_key_and_a_separate_stack_network(): void
    {
        $owner = $this->actor();
        $app = $this->stack($owner);
        StackRoute::create(['application_id' => $app->id, 'domain' => 'demo.example.test', 'exposure' => 'external', 'state' => 'pending']);
        $grantee = $this->actor();
        $app->update(['container_port' => 8788, 'provider_data' => [...$app->provider_data, 'path' => '/App/Dockerfile', 'agentosDashboard' => true,
            'resources' => ['memoryMiB' => 512, 'cpus' => 1.0, 'pids' => 128], 'environment' => ['APP_SECRET' => 'runtime-secret-fixture']]]);
        GitlabAccount::create(['user_id' => $owner->id, 'base' => 'https://gitlab.example.test', 'token' => 'personal-fixture', 'username' => 'owner']);
        $this->mock(StackSafety::class)->shouldReceive('verify')->once()->andReturn(['ok' => true]);
        Http::fake(function (Request $request) use ($app, $grantee) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/v4/projects/42') {
                return Http::response(['id' => 42, 'ssh_url_to_repo' => 'git@gitlab.example.test:team/demo.git']);
            }
            if ($path === '/api/v4/projects/42/deploy_keys') {
                $this->assertFalse($request['can_push']);
                $this->assertStringStartsWith('ssh-ed25519 ', $request['key']);

                return Http::response(['id' => 123], 201);
            }
            if ($path === '/api/v1/servers/server-fixture') {
                return Http::response(['ip' => '192.0.2.20', 'user' => 'olympra-coolify', 'settings' => ['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]]);
            }
            if ($path === '/api/v1/security/keys') {
                $this->assertTrue(str_contains($request['private_key'], 'BEGIN OPENSSH PRIVATE KEY'));

                return Http::response(['uuid' => 'repository-key'], 201);
            }
            if ($path === '/api/v1/servers/server-fixture/destinations') {
                $this->assertSame('olympra-'.str_replace('-', '', $app->id), $request['network']);

                return Http::response(['uuid' => 'stack-network'], 201);
            }
            if ($path === '/api/v1/applications/private-deploy-key') {
                $this->assertSame('stack-network', $request['destination_uuid']);
                $this->assertSame('/App/Dockerfile', $request['dockerfile_location']);
                $this->assertSame('8788', $request['ports_exposes']);
                $this->assertSame('512m', $request['limits_memory']);
                $this->assertSame('512m', $request['limits_memory_swap']);
                $this->assertSame('1', $request['limits_cpus']);
                $this->assertSame('--pids-limit=128', $request['custom_docker_run_options']);
                $this->assertSame('repository-key', $request['private_key_uuid']);
                $this->assertFalse($request['is_auto_deploy_enabled']);
                $this->assertFalse($request['instant_deploy']);
                $current = $app->fresh();
                $current->update(['provider_data' => [...$current->provider_data, 'access' => [(string) $grantee->id => 'view']]]);

                return Http::response(['uuid' => 'new-application'], 201);
            }
            if ($path === '/api/v1/applications/new-application' && $request->method() === 'GET') {
                return Http::response(['description' => 'Olympra managed '.$app->id, 'destination' => ['server' => ['uuid' => 'server-fixture']]]);
            }
            if ($path === '/api/v1/applications/new-application/storages') {
                if ($request->method() === 'GET') {
                    return Http::response(['persistent_storages' => [], 'file_storages' => []]);
                }
                $this->assertSame('POST', $request->method());
                $this->assertSame('/data', $request['mount_path']);
                $this->assertSame('persistent', $request['type']);
                $this->assertSame('olympra-'.str_replace('-', '', $app->id).'-agentos', $request['name']);
                $this->assertArrayNotHasKey('host_path', $request->data());

                return Http::response([], 201);
            }
            if ($path === '/api/v1/applications/new-application/envs/bulk') {
                $secret = collect($request['data'])->firstWhere('key', 'APP_SECRET');
                $this->assertTrue($secret['is_runtime']);
                $this->assertFalse($secret['is_buildtime']);
                $this->assertTrue($secret['is_shown_once']);
                $url = collect($request['data'])->firstWhere('key', 'OLYMPRA_APP_URL');
                $this->assertSame('https://demo.example.test', $url['value']);
                $this->assertTrue($url['is_runtime']);
                $this->assertTrue($url['is_buildtime']);
                $origin = collect($request['data'])->firstWhere('key', 'AGENTOS_ORIGIN');
                $this->assertSame('https://demo.example.test', $origin['value']);

                return Http::response([], 201);
            }
            if ($path === '/api/v1/applications/new-application') {
                return Http::response(['uuid' => 'new-application']);
            }
            if ($path === '/api/v1/deploy') {
                return Http::response(['deployments' => [['deployment_uuid' => 'new-deployment']]]);
            }
            throw new \RuntimeException('Unexpected endpoint: '.$path);
        });
        $result = app(CoolifyIntegration::class)->deploy($app, str_repeat('e', 40));
        $this->assertSame('new-deployment', $result['deployment']);
        $this->assertSame('new-application', $app->fresh()->provider_uuid);
        $this->assertSame('view', $app->fresh()->provider_data['access'][(string) $grantee->id]);
        $this->assertSame('ready', $app->fresh()->provider_data['stage']);
    }

    public function test_vm_becomes_ready_only_after_provider_validation_and_uses_the_pinned_host_key(): void
    {
        $admin = $this->actor('admin');
        $server = $this->server();
        $server->update(['coolify' => ['origin' => app(CoolifyClient::class)->origin(), 'state' => 'queued', 'environment' => 'test', 'stage' => 'creating_key']]);
        $directory = sys_get_temp_dir().'/olympra-coolify-connect-'.Str::uuid();
        mkdir($directory, 0700);
        file_put_contents($directory.'/known_hosts', '192.0.2.20 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFixture');
        file_put_contents($directory.'/coolify_ed25519', 'private-key-fixture');
        config(['olympra.ssh_directory' => $directory]);
        $this->mock(AnsibleRunner::class)->shouldReceive('run')->once()->withArgs(fn ($target, $action, $source) => $target->id === $server->id && $action === 'coolify' && $source['playbook'] === 'coolify-host.yml')->andReturn(['ok' => 1]);
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/v1/security/keys') {
                $this->assertSame('GET', $request->method());

                return Http::response([
                    ['uuid' => 'another-key', 'private_key' => 'other-private-key'],
                    ['uuid' => 'vm-key', 'private_key' => "private-key-fixture\n"],
                ]);
            }
            if ($path === '/api/v1/servers') {
                $this->assertSame('olympra-coolify', $request['user']);
                $this->assertSame('none', $request['proxy_type']);
                $this->assertSame('vm-key', $request['private_key_uuid']);
                $this->assertStringStartsWith('ssh-ed25519 ', $request['ssh_host_key']);

                return Http::response(['uuid' => 'new-server'], 201);
            }
            if ($path === '/api/v1/servers/new-server/validate') {
                return Http::response(['message' => 'Validation started.']);
            }
            if ($path === '/api/v1/servers/new-server') {
                return Http::response(['settings' => ['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]]);
            }
            if ($path === '/api/v1/projects') {
                return Http::response(['uuid' => 'new-project'], 201);
            }
            throw new \RuntimeException('Unexpected endpoint: '.$path);
        });
        try {
            (new ConnectCoolifyServer($server->id, $admin->id))->handle(app(CoolifyIntegration::class));
            $this->assertSame('ready', $server->fresh()->coolify['state']);
            $this->assertSame('new-server', $server->fresh()->coolify['uuid']);
        } finally {
            unlink($directory.'/known_hosts');
            unlink($directory.'/coolify_ed25519');
            rmdir($directory);
        }
    }
}
