<?php

namespace Tests\Feature;

use App\Filament\Pages\Login;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class UserProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::saveCurrent(Setting::current());
        Queue::fake();
    }

    private function user(string $role = 'viewer'): User
    {
        return User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'local_login_enabled' => true, 'managed_locally' => true]);
    }

    private function input(array $extra = []): array
    {
        return [...['name' => 'Christian', 'email' => 'person@example.test', 'role' => 'viewer', 'active' => true, 'localLogin' => true, 'password' => 'Valid-profile-password-123!', 'groups' => [], 'generateSsh' => false], ...$extra];
    }

    public function test_local_mfa_requires_a_confirmed_code_and_challenges_the_next_login(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $setup = $this->postJson('/api/me/mfa/setup')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $secret = $setup->json('secret');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $setup->json('qrCode'));
        $code = app(Google2FA::class)->getCurrentOtp($secret);

        $this->postJson('/api/me/mfa', ['password' => 'incorrect', 'code' => $code])->assertForbidden();
        $this->getJson('/api/me')->assertJsonPath('actor.mfaEnabled', false);
        $this->postJson('/api/me/mfa', ['password' => 'password', 'code' => $code])
            ->assertOk()->assertJsonCount(8, 'recoveryCodes');
        $this->actingAs($user->fresh())->getJson('/api/me')->assertJsonPath('actor.mfaEnabled', true)->assertDontSee($secret);
        $this->postJson('/api/logout')->assertOk();

        $login = Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate');
        $this->assertGuest();
        $login->assertSet('data.multiFactor.app.code', null)
            ->set('data.multiFactor.app.code', $code)
            ->call('authenticate')->assertHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_recovery_code_can_sign_in_once_and_an_unused_code_can_disable_mfa(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $secret = $this->postJson('/api/me/mfa/setup')->assertOk()->json('secret');
        $recoveryCodes = $this->postJson('/api/me/mfa', [
            'password' => 'password', 'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk()->json('recoveryCodes');
        $this->postJson('/api/logout')->assertOk();

        $login = Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate');
        $login->set('data.multiFactor.app.useRecoveryCode', true)
            ->set('data.multiFactor.app.recoveryCode', $recoveryCodes[0])
            ->call('authenticate')->assertHasNoErrors();
        $this->assertAuthenticatedAs($user);

        $this->deleteJson('/api/me/mfa', ['password' => 'password', 'code' => $recoveryCodes[0]])
            ->assertUnprocessable();
        $this->deleteJson('/api/me/mfa', ['password' => 'password', 'code' => $recoveryCodes[1]])
            ->assertOk();
        $this->actingAs($user->fresh())->getJson('/api/me')->assertJsonPath('actor.mfaEnabled', false);
    }

    public function test_profile_returns_the_stored_ssh_name_and_vm_assignments_only_to_admin(): void
    {
        $admin = $this->user('admin');
        $response = $this->actingAs($admin)->postJson('/api/users', $this->input(['sshUsername' => 'cwinkel']))->assertCreated()->assertJsonPath('ssh.username', 'cwinkel');
        $id = $response->json('id');
        $user = User::findOrFail($id);
        $server = ManagedServer::create(['name' => 'Server A', 'host' => '192.0.2.80', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [], 'ssh_access' => [['userId' => $id, 'sudo' => false]]]);
        $detail = $this->getJson('/api/users/'.$id)->assertOk()->assertJsonPath('servers.0.id', $server->id)->assertJsonPath('servers.0.sudo', false)->assertJsonPath('ssh.username', 'cwinkel');
        $this->assertStringNotContainsString($user->password, $detail->getContent());
        $this->actingAs($user)->getJson('/api/users/'.$admin->id)->assertForbidden();
    }

    public function test_ssh_rename_keeps_the_old_name_reserved_to_the_same_identity(): void
    {
        $admin = $this->user('admin');
        $response = $this->actingAs($admin)->postJson('/api/users', $this->input(['sshUsername' => 'cwinkel']))->assertCreated();
        $id = $response->json('id');
        $this->putJson('/api/users/'.$id, $this->input(['sshUsername' => 'christian']))->assertOk()->assertJsonPath('ssh.username', 'christian');
        $this->postJson('/api/users', $this->input(['email' => 'other@example.test', 'sshUsername' => 'cwinkel']))->assertUnprocessable();
        $this->assertDatabaseHas('ssh_account_names', ['name' => 'cwinkel', 'user_id' => $id]);
        $this->assertDatabaseHas('ssh_account_names', ['name' => 'christian', 'user_id' => $id]);
        $this->putJson('/api/users/'.$id, $this->input(['sshUsername' => 'cwinkel']))->assertOk();
    }

    public function test_system_and_automation_names_and_invalid_names_are_rejected(): void
    {
        $this->actingAs($this->user('admin'));
        foreach (['root', 'olympra-automation', 'www-data', 'BadName', 'name;whoami', 'opuser999999'] as $name) {
            $this->postJson('/api/users', $this->input(['sshUsername' => $name]))->assertUnprocessable();
        }
        $this->assertDatabaseCount('ssh_account_names', 0);
    }

    public function test_generating_or_replacing_key_preserves_a_custom_ssh_name(): void
    {
        $admin = $this->user('admin');
        $directory = sys_get_temp_dir().'/olympra-profile-key-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        config(['olympra.pending_ssh_directory' => $directory]);
        try {
            $response = $this->actingAs($admin)->postJson('/api/users', $this->input(['sshUsername' => 'cwinkel', 'generateSsh' => true]))->assertCreated();
            $id = $response->json('id');
            $this->assertSame('cwinkel', User::findOrFail($id)->ssh_username);
            $this->postJson('/api/users/'.$id.'/ssh-key', ['replace' => true])->assertCreated()->assertJsonPath('username', 'cwinkel');
            $this->assertDatabaseHas('ssh_account_names', ['name' => 'cwinkel', 'user_id' => $id]);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
