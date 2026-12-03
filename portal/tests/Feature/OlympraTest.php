<?php

namespace Tests\Feature;

use App\Filament\Pages\Login;
use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\GitlabAccount;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Services\Identity;
use App\Services\Target;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class OlympraTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        Setting::saveCurrent(Setting::current());
        Queue::fake();
    }

    private function person(string $name, string $role = 'operator', array $groups = []): User
    {
        return User::create(['name' => $name, 'email' => $name.'@example.test', 'subject' => $name === 'admin' ? 'local:breakglass' : 'authentik:'.$name,
            'password' => 'very-long-test-password', 'role' => $role, 'groups' => $groups, 'authentik_token' => 'secret-'.$name,
            'identity_expires_at' => now()->addHour(), 'identity_checked_at' => now()]);
    }

    private function server(array $groups = ['team-a']): ManagedServer
    {
        return ManagedServer::create(['name' => 'Testhost', 'host' => 'test.example', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => $groups, 'subjects' => []]);
    }

    private function authenticate(User $user): void
    {
        Http::swap(new Factory);
        Setting::saveCurrent([...Setting::current(), 'authMode' => 'authentik']);
        Http::fake(['https://auth.dero-groep.nl/application/o/userinfo/' => Http::response(['sub' => substr($user->subject, 10), 'groups' => $user->groups])]);
        $this->actingAs($user);
    }

    public function test_superuser_can_set_and_clear_the_public_url(): void
    {
        $url = 'https://olympra.example.test';
        $payload = [...Setting::current(), 'publicUrl' => $url.'/'];

        $operator = $this->person('operator');
        $operator->update(['subject' => 'local:operator']);
        $this->actingAs($operator)->postJson('/api/settings', $payload)->assertForbidden();
        $this->actingAs($this->person('admin', 'admin'));
        $this->postJson('/api/settings', [...$payload, 'publicUrl' => $url.'/login'])->assertJsonValidationErrors('publicUrl');
        $this->postJson('/api/settings', $payload)->assertOk();
        $this->getJson('/api/settings')->assertJsonPath('publicUrl', $url)->assertJsonPath('activePublicUrl', $url);
        $this->postJson('/api/settings', [...$payload, 'publicUrl' => ''])->assertOk();
        $this->getJson('/api/settings')->assertJsonPath('publicUrl', '')->assertJsonPath('activePublicUrl', config('app.url'));
    }

    public function test_workspace_redirects_guests_to_the_public_login_url(): void
    {
        Setting::saveCurrent([...Setting::current(), 'publicUrl' => 'https://olympra.example.test']);

        $this->get('/workspace')->assertRedirect('https://olympra.example.test/login');
    }

    public function test_login_uses_the_public_url_for_livewire(): void
    {
        Setting::saveCurrent([...Setting::current(), 'publicUrl' => 'https://olympra.example.test']);

        $html = $this->get('/login')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~src="https://olympra\.example\.test/livewire[^"]+\.js\?~', $html);
        $this->assertMatchesRegularExpression('~data-update-uri="https://olympra\.example\.test/livewire[^"]+/update"~', $html);
    }

    public function test_login_page_and_local_breakglass_with_filament(): void
    {
        $this->get('/login')->assertOk()->assertSee('Welkom bij Olympra');
        $this->getJson('/api/servers')->assertUnauthorized();
        $admin = $this->person('admin', 'admin');
        $this->withSession(['url.intended' => 'https://192.168.40.202:8444/workspace']);
        Livewire::test(Login::class)->fillForm(['email' => $admin->email, 'password' => 'very-long-test-password'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect('/workspace');
        $this->assertAuthenticatedAs($admin);
        $this->get('/workspace')->assertOk()->assertSee('olympra-workspace');
    }

    public function test_host_access_is_filtered_and_direct_access_is_denied(): void
    {
        $user = $this->person('alice', 'operator', ['olympra-operators', 'team-a']);
        $own = $this->server();
        $other = $this->server(['team-b']);
        $this->authenticate($user);
        $this->getJson('/api/servers')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $own->id);
        $this->getJson('/api/servers/'.$other->id)->assertNotFound();
        $this->postJson('/api/servers/'.$other->id.'/refresh')->assertNotFound();
        $this->getJson('/api/settings')->assertForbidden();
        $own->update(['groups' => []]);
        $this->getJson('/api/servers/'.$own->id)->assertNotFound();
    }

    public function test_viewer_cannot_deploy_or_edit_settings_and_operator_cannot_deploy_another_users_app(): void
    {
        $viewer = $this->person('viewer', 'viewer', ['olympra-viewers', 'team-a']);
        $host = $this->server();
        $this->authenticate($viewer);
        $this->postJson('/api/servers/'.$host->id.'/refresh')->assertForbidden();
        $this->postJson('/api/settings', [])->assertForbidden();
        $owner = $this->person('owner', 'operator', ['olympra-operators', 'team-a']);
        $other = $this->person('other', 'operator', ['olympra-operators', 'team-a']);
        $app = Application::create(['server_id' => $host->id, 'user_id' => $owner->id, 'slug' => 'demo', 'project' => 1, 'port' => 20080, 'container_port' => 8080]);
        $this->authenticate($other);
        $this->postJson('/api/apps/'.$app->id.'/deploy', ['revision' => 'main'])->assertNotFound();
        $this->getJson('/api/servers/'.$host->id)->assertJsonCount(1, 'apps')->assertJsonPath('apps.0.canDeploy', false)->assertJsonPath('apps.0.canConfigureHook', false);
    }

    public function test_gitlab_tokens_are_personal_encrypted_and_not_returned(): void
    {
        $a = $this->person('alice', 'operator', ['olympra-operators']);
        $b = $this->person('bob', 'operator', ['olympra-operators']);
        Setting::saveCurrent([...Setting::current(), 'authMode' => 'authentik', 'gitlabUrl' => 'https://gitlab.example']);
        foreach ([$a, $b] as $user) {
            $this->authenticate($user);
            Http::swap(new Factory);
            Http::fake(['*userinfo*' => Http::response(['sub' => substr($user->subject, 10), 'groups' => $user->groups]), 'https://gitlab.example/api/v4/user' => Http::response(['state' => 'active', 'username' => $user->name])]);
            $this->postJson('/api/gitlab', ['token' => 'personal-token-'.$user->name])->assertOk();
            $this->getJson('/api/gitlab')->assertJsonPath('username', $user->name)->assertJsonMissingPath('token');
        }
        $this->assertStringNotContainsString('personal-token', DB::table('gitlab_accounts')->where('user_id', $a->id)->value('token'));
        $this->assertSame('personal-token-alice', GitlabAccount::where('user_id', $a->id)->first()->token);
        $this->assertSame('personal-token-bob', GitlabAccount::where('user_id', $b->id)->first()->token);
    }

    public function test_authentik_requires_successful_admin_test_and_never_exposes_secret(): void
    {
        $this->actingAs($this->person('admin', 'admin'));
        $settings = Setting::current();
        $settings['oidc']['clientSecret'] = 'secret';
        Setting::saveCurrent($settings);
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('oidc.clientSecret', '');
        $data = [...$settings, 'authMode' => 'authentik'];
        $this->postJson('/api/settings', $data)->assertUnprocessable();
        Setting::saveCurrent([...$settings, 'oidcVerified' => hash('sha256', serialize($settings['oidc']))]);
        $this->postJson('/api/settings', $data)->assertOk();
        $this->getJson('/api/me')->assertJsonPath('actor.role', 'admin');
    }

    public function test_authentik_group_revocation_denies_writes_and_expired_identity_denies_reads(): void
    {
        $user = $this->person('alice', 'operator', ['olympra-operators', 'team-a']);
        $host = $this->server();
        $this->authenticate($user);
        Http::swap(new Factory);
        Http::fake(['*userinfo*' => Http::response(['sub' => 'alice', 'groups' => []])]);
        $this->postJson('/api/servers/'.$host->id.'/refresh')->assertForbidden();
        $user->update(['identity_expires_at' => now()->subMinute()]);
        $this->getJson('/api/servers')->assertUnauthorized();
    }

    public function test_queued_job_rechecks_server_rights_before_touching_target(): void
    {
        $user = $this->person('admin', 'admin');
        $host = $this->server();
        $job = Deployment::create(['server_id' => $host->id, 'user_id' => $user->id, 'action' => 'inventory', 'state' => 'queued']);
        $user->update(['role' => 'viewer']);
        $target = \Mockery::mock(Target::class);
        $target->shouldNotReceive('run');
        (new RunDeployment($job->id))->handle($target, app(Identity::class));
        $this->assertSame('failed', $job->fresh()->state);
    }

    public function test_authentik_callback_rejects_missing_and_expired_state_before_network_access(): void
    {
        Http::preventStrayRequests();
        $this->get('/auth/authentik/callback?code=invalid')->assertUnauthorized();
        $this->withSession(['auth_started_at' => time() - 400])->get('/auth/authentik/callback?code=invalid')->assertUnauthorized();
    }

    public function test_state_mismatch_is_rejected_and_redirect_uses_pkce(): void
    {
        $settings = Setting::current();
        $settings['authMode'] = 'authentik';
        $settings['oidc']['clientId'] = 'client';
        $settings['oidc']['clientSecret'] = 'secret';
        Setting::saveCurrent($settings);
        $response = $this->get('/auth/authentik/redirect');
        $response->assertRedirect();
        $this->assertStringContainsString('code_challenge_method=S256', $response->headers->get('Location'));
        $this->assertStringNotContainsString('goauthentik.io', $response->headers->get('Location'));
        $this->get('/auth/authentik/callback?code=invalid&state=wrong-state')->assertUnauthorized();
        $this->get('/auth/authentik/callback?code=invalid&state=wrong-state')->assertUnauthorized();
    }

    public function test_proxmox_connection_is_admin_only_and_uses_masked_encrypted_credentials(): void
    {
        $this->actingAs($this->person('admin', 'admin'));
        $settings = Setting::current();
        $settings['proxmox'] = ['url' => 'https://pve.example:8006', 'tokenId' => 'olympra@pve!hub', 'tokenSecret' => 'private-test-secret'];
        Setting::saveCurrent($settings);
        Http::fake(['https://pve.example:8006/api2/json/cluster/resources' => Http::response(['data' => [['type' => 'node', 'node' => 'pve1']]])]);
        $this->postJson('/api/proxmox/test')->assertOk()->assertJsonPath('resources.0.node', 'pve1');
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'PVEAPIToken=olympra@pve!hub=private-test-secret'));
        $this->getJson('/api/settings')->assertJsonPath('proxmox.tokenSecret', '');
        $this->assertStringNotContainsString('private-test-secret', DB::table('settings')->value('value'));
        $other = $this->person('alice', 'operator', ['olympra-operators']);
        $this->authenticate($other);
        $this->postJson('/api/proxmox/test')->assertForbidden();
    }

    public function test_csrf_middleware_is_enforced_for_session_writes(): void
    {
        $this->actingAs($this->person('admin', 'admin'));
        $this->app['env'] = 'local'; // Explicitly enable the real CSRF middleware in this test.
        $this->postJson('/api/logout')->assertStatus(419);
    }

    public function test_own_project_is_frozen_to_commit_queued_and_processed_without_forwarding_gitlab_token(): void
    {
        $user = $this->person('admin', 'admin');
        $server = $this->server();
        $this->actingAs($user);
        Setting::saveCurrent([...Setting::current(), 'gitlabUrl' => 'https://gitlab.example']);
        GitlabAccount::create(['user_id' => $user->id, 'base' => 'https://gitlab.example', 'token' => 'private-personal-token', 'username' => 'admin']);
        $sha = str_repeat('a', 40);
        Http::fake(['*repository/commits/*' => Http::response(['id' => $sha]), '*archive.tar.gz*' => Http::response('archive-bytes')]);
        $appId = $this->postJson('/api/apps', ['serverId' => $server->id, 'project' => 123, 'slug' => 'demo', 'port' => 20080, 'containerPort' => 8080])->assertCreated()->json('id');
        $jobId = $this->postJson('/api/apps/'.$appId.'/deploy', ['revision' => 'main'])->assertAccepted()->assertJsonPath('sha', $sha)->json('id');
        Queue::assertPushed(RunDeployment::class);
        $target = \Mockery::mock(Target::class);
        $target->shouldReceive('run')->once()->withArgs(function ($host, $payload) use ($server, $sha): bool {
            return $host->id === $server->id && $payload['sha'] === $sha && $payload['archive'] === base64_encode('archive-bytes')
                && ! str_contains(json_encode($payload), 'private-personal-token');
        })->andReturn(['sha' => $sha, 'status' => 'running']);
        (new RunDeployment($jobId))->handle($target, app(Identity::class));
        $this->assertSame('succeeded', Deployment::findOrFail($jobId)->state);
    }
}
