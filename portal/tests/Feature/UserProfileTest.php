<?php

namespace Tests\Feature;

use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
