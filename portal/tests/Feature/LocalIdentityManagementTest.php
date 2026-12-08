<?php

namespace Tests\Feature;

use App\Filament\Pages\Login;
use App\Jobs\SendLocalPasswordReset;
use App\Jobs\SendWelcomeMail;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Services\Identity;
use App\Services\WelcomeMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class LocalIdentityManagementTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Local-password-for-tests-123!';

    protected function setUp(): void
    {
        parent::setUp();
        Setting::saveCurrent(Setting::current());
    }

    private function local(string $email = 'person@example.test', string $role = 'viewer'): User
    {
        return User::factory()->create(['email' => $email, 'subject' => 'local:'.Str::uuid(), 'password' => self::PASSWORD, 'role' => $role, 'groups' => [], 'local_login_enabled' => true, 'managed_locally' => true]);
    }

    private function admin(): User
    {
        return User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin', 'local_login_enabled' => true, 'password' => self::PASSWORD]);
    }

    private function oidc(array $identities): void
    {
        Setting::saveCurrent([...Setting::current(), 'authMode' => 'authentik', 'oidc' => [...Setting::current()['oidc'], 'clientId' => 'client', 'clientSecret' => 'secret']]);
        $provider = \Mockery::mock();
        foreach (['setConfig', 'setHttpClient', 'enablePKCE', 'setScopes'] as $method) {
            $provider->shouldReceive($method)->andReturnSelf();
        }
        $provider->shouldReceive('user')->andReturn(...$identities);
        Socialite::shouldReceive('driver')->with('authentik')->andReturn($provider);
    }

    private function identity(string $email = 'person@example.test', string $subject = 'provider-subject'): SocialiteUser
    {
        return SocialiteUser::fake(['id' => $subject, 'email' => $email, 'groups' => ['olympra-admins'], 'token' => 'private-oidc-token', 'refreshToken' => 'private-refresh-token']);
    }

    public function test_local_login_and_permissions_work_without_authentik(): void
    {
        $user = $this->local();
        Http::preventStrayRequests();
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => self::PASSWORD])->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($user);
        app(Identity::class)->refresh($user, true);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('actor.localLogin', true);
        Http::assertNothingSent();
    }

    public function test_disabled_local_accounts_cannot_sign_in_or_use_existing_sessions(): void
    {
        $user = $this->local();
        $user->update(['is_active' => false]);
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => self::PASSWORD])->call('authenticate')->assertHasFormErrors(['email']);
        $this->actingAs($user)->getJson('/api/me')->assertForbidden();
    }

    public function test_emergency_login_requires_its_own_email_address(): void
    {
        $admin = $this->admin();
        $user = $this->local();
        Livewire::test(Login::class)->fillForm(['email' => 'other@example.test', 'password' => self::PASSWORD])
            ->call('authenticate')->assertHasFormErrors(['email']);
        $this->assertGuest();
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => self::PASSWORD])
            ->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($admin->id, auth()->id());
    }

    public function test_only_administrators_can_manage_users_and_groups(): void
    {
        $this->getJson('/api/users')->assertUnauthorized();
        $this->actingAs($this->local());
        $this->getJson('/api/users')->assertForbidden();
        $this->postJson('/api/users', [])->assertForbidden();
        $this->postJson('/api/groups', [])->assertForbidden();
    }

    public function test_welcome_mail_settings_keep_credentials_private_and_queue_only_for_new_active_accounts(): void
    {
        $this->actingAs($this->local())->getJson('/api/welcome-mail')->assertForbidden();
        $this->actingAs($this->admin());
        $settings = ['enabled' => true, 'host' => 'smtp.example.test', 'port' => 587,
            'scheme' => 'smtp', 'username' => 'sender', 'password' => 'smtp-test-secret',
            'fromAddress' => 'sender@example.test', 'subject' => 'Welkom bij {hubnaam}', 'body' => 'Hallo {naam}. {aanmeldlink}'];
        $this->postJson('/api/welcome-mail', $settings)->assertOk();
        $this->getJson('/api/welcome-mail')->assertOk()->assertJsonPath('hasPassword', true)->assertJsonMissingPath('password');
        $this->getJson('/api/settings')->assertOk()->assertJsonMissingPath('welcomeMail');
        $this->assertStringNotContainsString('smtp-test-secret', (string) DB::table('settings')->value('value'));

        Queue::fake();
        $person = ['name' => 'New member', 'email' => 'new@example.test', 'role' => 'viewer',
            'active' => true, 'localLogin' => true, 'password' => self::PASSWORD, 'groups' => []];
        $id = $this->postJson('/api/users', $person)->assertCreated()->json('id');
        $this->putJson('/api/users/'.$id, $person)->assertOk();
        $this->postJson('/api/users', [...$person, 'email' => 'disabled@example.test', 'active' => false])->assertCreated();
        Queue::assertPushed(SendWelcomeMail::class, 1);
        Queue::assertPushed(SendWelcomeMail::class, fn ($job) => $job->userId === $id && $job->email === $person['email']);
    }

    public function test_local_password_reset_is_single_use_and_linked_accounts_are_excluded(): void
    {
        $local = $this->local('unlinked@example.test');
        $linked = $this->local('linked@example.test');
        $linked->update(['authentik_subject' => 'provider-subject']);
        $disabled = $this->local('disabled@example.test');
        $disabled->update(['is_active' => false]);
        Setting::saveCurrent([...Setting::current(), 'welcomeMail' => ['host' => 'smtp.example.test', 'fromAddress' => 'hub@example.test']]);
        $mailer = \Mockery::mock(WelcomeMail::class)->makePartial();
        $token = null;
        $mailer->shouldReceive('sendPasswordReset')->once()->withArgs(function (User $user, string $resetToken) use ($local, &$token): bool {
            $token = $resetToken;

            return $user->is($local);
        });
        foreach ([$linked, $disabled, $local] as $user) {
            (new SendLocalPasswordReset($user->email))->handle($mailer);
        }
        $this->assertIsString($token);
        $password = 'New-password-for-tests-123!';
        $data = ['email' => $local->email, 'password' => $password, 'password_confirmation' => $password];
        $this->post('/wachtwoord-herstellen/'.$token, $data)->assertRedirect('/login');
        $this->assertTrue(Hash::check($password, $local->fresh()->password));
        $this->post('/wachtwoord-herstellen/'.$token, $data)->assertSessionHasErrors('email');

        $linkedToken = Password::broker('users')->createToken($linked);
        $this->post('/wachtwoord-herstellen/'.$linkedToken, [...$data, 'email' => $linked->email])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check(self::PASSWORD, $linked->fresh()->password));
    }

    public function test_admin_can_create_local_user_and_assign_group_based_server_access(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $group = $this->postJson('/api/groups', ['name' => 'team-a', 'description' => 'Test team'])->assertCreated()->json();
        $response = $this->postJson('/api/users', ['name' => 'Person', 'email' => 'PERSON@example.test', 'role' => 'operator', 'active' => true, 'localLogin' => true, 'password' => self::PASSWORD, 'groups' => ['team-a']])->assertCreated()->assertJsonPath('email', 'person@example.test')->assertDontSee(self::PASSWORD);
        $user = User::findOrFail($response->json('id'));
        $server = ManagedServer::create(['name' => 'Server', 'host' => '192.0.2.5', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => ['team-a'], 'subjects' => []]);
        $this->actingAs($user)->getJson('/api/servers')->assertJsonCount(1)->assertJsonPath('0.id', $server->id);
        $this->actingAs($admin)->deleteJson('/api/groups/'.$group['id'])->assertOk();
        $this->assertSame([], $user->fresh()->groups);
        $this->assertSame([], $server->fresh()->groups);
    }

    public function test_no_self_lockout_or_breakglass_modification_is_allowed(): void
    {
        $admin = $this->local('admin@example.test', 'admin');
        $root = $this->admin();
        $this->actingAs($admin);
        $data = ['name' => 'Admin', 'email' => $admin->email, 'role' => 'viewer', 'active' => true, 'localLogin' => true, 'groups' => []];
        $this->putJson('/api/users/'.$admin->id, $data)->assertUnprocessable();
        $this->putJson('/api/users/'.$root->id, $data)->assertUnprocessable();
    }

    public function test_matching_email_requires_local_password_and_preserves_the_account_and_rights(): void
    {
        $user = $this->local();
        $user->update(['role' => 'operator', 'groups' => ['team-a']]);
        $subject = $user->subject;
        $hash = $user->password;
        $this->oidc([$this->identity('PERSON@example.test'), $this->identity('changed@example.test')]);
        $this->withSession(['auth_started_at' => time()])->get('/auth/authentik/callback')->assertRedirect('/auth/authentik/link');
        $this->assertGuest();
        $this->assertNull($user->fresh()->authentik_subject);
        $this->get('/auth/authentik/link')->assertOk()->assertSee('person@example.test')->assertDontSee('private-oidc-token');
        $this->post('/auth/authentik/link', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertGuest();
        $this->post('/auth/authentik/link', ['password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame($subject, $user->subject);
        $this->assertSame('operator', $user->role);
        $this->assertSame(['team-a'], $user->groups);
        $this->assertSame($hash, $user->password);
        $this->assertSame('provider-subject', $user->authentik_subject);
        $this->assertStringNotContainsString('private-oidc-token', DB::table('users')->where('id', $user->id)->value('authentik_token'));
        $this->post('/auth/authentik/link', ['password' => self::PASSWORD])->assertUnauthorized();
        Auth::logout();
        $this->withSession(['auth_started_at' => time()])->get('/auth/authentik/callback')->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertSame('person@example.test', $user->fresh()->email);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_linking_authentik_requires_the_local_second_factor_when_configured(): void
    {
        $user = $this->local();
        $authenticator = app(Google2FA::class);
        $secret = $authenticator->generateSecretKey();
        $user->saveAppAuthenticationSecret($secret);
        $this->oidc([$this->identity()]);

        $this->withSession(['auth_started_at' => time()])->get('/auth/authentik/callback')
            ->assertRedirect('/auth/authentik/link');
        $this->get('/auth/authentik/link')->assertOk()->assertSee('Code uit je authenticator-app');
        $this->post('/auth/authentik/link', ['password' => self::PASSWORD])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post('/auth/authentik/link', ['password' => self::PASSWORD, 'code' => $authenticator->getCurrentOtp($secret)])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_expired_link_and_provider_changes_do_not_link_accounts(): void
    {
        $user = $this->local();
        $this->oidc([$this->identity()]);
        $this->withSession(['auth_started_at' => time()])->get('/auth/authentik/callback')->assertRedirect('/auth/authentik/link');
        $encrypted = session('auth_pending_link');
        $pending = json_decode(Crypt::decryptString($encrypted), true);
        $pending['expires'] = time() - 1;
        $this->withSession(['auth_pending_link' => Crypt::encryptString(json_encode($pending))])->post('/auth/authentik/link', ['password' => self::PASSWORD])->assertUnauthorized();
        $this->withSession(['auth_pending_link' => $encrypted]);
        Setting::saveCurrent([...Setting::current(), 'oidc' => [...Setting::current()['oidc'], 'clientId' => 'changed-client']]);
        $this->post('/auth/authentik/link', ['password' => self::PASSWORD])->assertUnauthorized();
        $this->assertNull($user->fresh()->authentik_subject);
    }

    public function test_breakglass_cannot_be_linked(): void
    {
        $root = $this->admin();
        $this->oidc([$this->identity($root->email)]);
        $this->withSession(['auth_started_at' => time()])->get('/auth/authentik/callback')->assertForbidden();
        $this->assertNull($root->fresh()->authentik_subject);
    }

    public function test_disabled_account_cannot_be_linked_by_matching_email(): void
    {
        $user = $this->local();
        $user->update(['is_active' => false]);
        $this->oidc([$this->identity()]);
        $this->withSession(['auth_started_at' => time()])->get('/auth/authentik/callback')->assertForbidden();
        $this->assertNull($user->fresh()->authentik_subject);
    }

    public function test_legacy_account_with_local_access_does_not_require_authentik(): void
    {
        $user = $this->local();
        $user->update(['subject' => 'authentik:legacy']);
        Http::preventStrayRequests();
        $this->actingAs($user)->getJson('/api/me')->assertOk();
        Http::assertNothingSent();
    }

    public function test_link_confirmation_cannot_claim_an_identity_already_bound_to_another_user(): void
    {
        $user = $this->local();
        $this->oidc([$this->identity()]);
        $this->withSession(['auth_started_at' => time()])->get('/auth/authentik/callback')->assertRedirect('/auth/authentik/link');
        $other = $this->local('other@example.test');
        $other->update(['authentik_subject' => 'provider-subject', 'authentik_issuer' => rtrim(Setting::current()['oidc']['issuer'], '/')]);
        $this->post('/auth/authentik/link', ['password' => self::PASSWORD])->assertConflict();
        $this->assertNull($user->fresh()->authentik_subject);
        $this->assertGuest();
    }

    public function test_linking_another_provider_never_reuses_an_old_refresh_token(): void
    {
        $user = $this->local();
        $user->update(['authentik_issuer' => 'https://old.example.test/issuer', 'authentik_subject' => 'old-subject', 'authentik_refresh_token' => 'old-provider-secret']);
        $identity = $this->identity();
        $identity->refreshToken = null;
        $this->oidc([$identity]);
        $this->withSession(['auth_started_at' => time()])->get('/auth/authentik/callback')->assertRedirect('/auth/authentik/link');
        $this->post('/auth/authentik/link', ['password' => self::PASSWORD])->assertRedirect('/');
        $this->assertNull($user->fresh()->authentik_refresh_token);
    }

    public function test_unknown_authentik_identity_is_not_provisioned_or_granted_provider_roles(): void
    {
        $this->oidc([$this->identity('unknown@example.test')]);
        $this->withSession(['auth_started_at' => time()])->get('/auth/authentik/callback')->assertForbidden();
        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
    }

    public function test_local_admin_can_test_oidc_without_external_role_groups(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $identity = $this->identity($admin->email);
        $identity->setRaw(['email' => $admin->email]);
        $this->oidc([$identity]);
        $this->withSession(['auth_started_at' => time(), 'auth_test_user' => $admin->id])->get('/auth/authentik/callback')->assertRedirect('/');
        $this->assertNotEmpty(Setting::current()['oidcVerified']);
        $this->assertAuthenticatedAs($admin);
    }
}
