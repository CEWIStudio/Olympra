<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Jobs\ReconcileSshAccess;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\GitlabAccount;
use App\Models\InfrastructureRun;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\AutomaticSshAccess;
use App\Services\PersonalSshKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserDeletionTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RefreshIdentity::class);
        Queue::fake();
        Http::preventStrayRequests();
        Setting::saveCurrent(Setting::current());
        $this->directory = sys_get_temp_dir().'/olympra-delete-'.Str::uuid();
        mkdir($this->directory, 0700);
        config(['olympra.pending_ssh_directory' => $this->directory]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function person(string $role = 'operator', string $name = 'Christian Winkel'): User
    {
        $user = User::factory()->create(['name' => $name, 'subject' => 'local:'.Str::uuid(), 'role' => $role, 'groups' => [], 'local_login_enabled' => true, 'managed_locally' => true, 'password' => 'Test-user-password-for-deletion-123!']);
        app(PersonalSshKeys::class)->assignUsername($user, null);

        return $user;
    }

    public function test_only_super_users_can_delete_and_confirmation_self_and_breakglass_are_protected(): void
    {
        $target = $this->person();
        $this->deleteJson('/api/users/'.$target->id, ['confirm' => true])->assertUnauthorized();
        foreach (['operator', 'viewer'] as $role) {
            $this->actingAs($this->person($role))->deleteJson('/api/users/'.$target->id, ['confirm' => true])->assertForbidden();
        }
        $root = $this->person('admin');
        $this->actingAs($root)->deleteJson('/api/users/'.$target->id, [])->assertUnprocessable();
        $this->deleteJson('/api/users/'.$root->id, ['confirm' => true])->assertUnprocessable();
        $emergency = $this->person('admin', 'Emergency');
        $emergency->update(['subject' => 'local:breakglass']);
        $this->deleteJson('/api/users/'.$emergency->id, ['confirm' => true])->assertUnprocessable();
        $this->assertNotNull($target->fresh());
        Queue::assertNothingPushed();
    }

    public function test_delete_revokes_credentials_and_assignments_cancels_waiting_tasks_and_retains_vms_apps_and_history(): void
    {
        $root = $this->person('admin', 'Super User');
        $target = $this->person();
        $oldEmail = $target->email;
        DB::table('password_reset_tokens')->insert(['email' => $oldEmail, 'token' => 'OLD-RESET-TOKEN', 'created_at' => now()]);
        $downloadId = str_repeat('a', 64);
        $keyPath = app(PersonalSshKeys::class)->path($downloadId);
        file_put_contents($keyPath, Crypt::encryptString('PRIVATE-DELETE-TEST'));
        $target->forceFill(['ssh_public_key' => 'ssh-ed25519 AAAATEST person', 'ssh_download_id' => $downloadId, 'ssh_download_expires_at' => now()->addDay(), 'authentik_subject' => 'old-subject', 'authentik_issuer' => 'https://auth.example.test', 'authentik_token' => 'OIDC-TOKEN-TEST', 'authentik_refresh_token' => 'OIDC-REFRESH-TEST'])->save();
        $server = ManagedServer::create(['name' => 'owned-vm', 'host' => '192.0.2.10', 'port' => 22, 'ssh_user' => 'olympra-apps', 'ansible_ready' => true, 'groups' => [], 'subjects' => [$target->subject, $root->subject], 'ssh_access' => [['userId' => $target->id, 'sudo' => true]]]);
        $provision = VmProvision::create(['user_id' => $target->id, 'server_id' => $server->id, 'cluster_key' => str_repeat('a', 64), 'vmid' => 101, 'state' => 'succeeded', 'stage' => 'ready', 'plan' => ['name' => 'owned-vm', 'node' => 'pve1']]);
        $pending = VmProvision::create(['user_id' => $target->id, 'cluster_key' => str_repeat('a', 64), 'vmid' => 102, 'state' => 'queued', 'stage' => 'queued', 'plan' => ['name' => 'pending-vm']]);
        $app = Application::create(['server_id' => $server->id, 'user_id' => $target->id, 'slug' => 'owned-app', 'project' => 1, 'port' => 20080, 'container_port' => 8080, 'auto_deploy' => true, 'webhook_secret_hash' => hash('sha256', 'WEBHOOK-TEST')]);
        $deployment = Deployment::create(['server_id' => $server->id, 'application_id' => $app->id, 'user_id' => $target->id, 'action' => 'deploy', 'state' => 'queued']);
        $history = Deployment::create(['server_id' => $server->id, 'application_id' => $app->id, 'user_id' => $target->id, 'action' => 'deploy', 'state' => 'succeeded']);
        $run = ManagementRun::create(['server_id' => $server->id, 'user_id' => $target->id, 'action' => 'update', 'state' => 'queued', 'plan' => []]);
        $infra = InfrastructureRun::create(['provision_id' => $provision->id, 'user_id' => $target->id, 'state' => 'ready', 'desired' => []]);
        GitlabAccount::create(['user_id' => $target->id, 'base' => 'https://gitlab.example.test', 'token' => 'GITLAB-TEST-TOKEN', 'username' => 'person']);
        DB::table('sessions')->insert(['id' => 'delete-test-session', 'user_id' => $target->id, 'payload' => 'test', 'last_activity' => time()]);
        $response = $this->actingAs($root)->deleteJson('/api/users/'.$target->id, ['confirm' => true])->assertOk()->assertJsonPath('ok', true);
        $this->assertNull(User::find($target->id));
        $removed = User::withTrashed()->findOrFail($target->id);
        $this->assertTrue($removed->trashed());
        $this->assertFalse($removed->is_active);
        $this->assertFalse($removed->local_login_enabled);
        foreach (['ssh_public_key', 'ssh_download_id', 'authentik_subject', 'authentik_token', 'authentik_refresh_token'] as $field) {
            $this->assertNull($removed->$field);
        }
        $this->assertNotSame($oldEmail, $removed->email);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $oldEmail]);
        $this->assertFileDoesNotExist($keyPath);
        $this->assertDatabaseMissing('gitlab_accounts', ['user_id' => $target->id]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
        $this->assertNotContains($target->subject, $server->fresh()->subjects);
        $this->assertContains($root->subject, $server->fresh()->subjects);
        $this->assertSame('succeeded', $provision->fresh()->state);
        $this->assertSame('cancelled', $pending->fresh()->state);
        $this->assertSame('succeeded', $history->fresh()->state);
        $this->assertSame('cancelled', $deployment->fresh()->state);
        $this->assertSame('cancelled', $run->fresh()->state);
        $this->assertSame('cancelled', $infra->fresh()->state);
        $this->assertFalse($app->fresh()->auto_deploy);
        $this->assertNull($app->fresh()->webhook_secret_hash);
        $this->getJson('/api/servers/'.$server->id)->assertOk()->assertJsonPath('apps.0.ownerDeleted', true)->assertJsonPath('apps.0.canDeploy', false)->assertJsonPath('apps.0.canConfigureHook', false);
        $this->withHeaders(['X-Gitlab-Token' => 'WEBHOOK-TEST', 'X-Gitlab-Event' => 'Push Hook'])->postJson('/hooks/gitlab/'.$app->id, [])->assertForbidden();
        $this->assertDatabaseHas('ssh_account_names', ['name' => 'cwi', 'user_id' => $target->id]);
        Queue::assertPushed(ReconcileSshAccess::class);
        $this->assertSame([], app(AutomaticSshAccess::class)->grants($server->fresh()));
        $this->getJson('/api/users')->assertOk()->assertDontSee($oldEmail);
        $this->getJson('/api/users/'.$target->id)->assertNotFound();
        $this->putJson('/api/users/'.$target->id, [])->assertNotFound();
        $this->deleteJson('/api/users/'.$target->id, ['confirm' => true])->assertNotFound();
        $this->assertFalse(Auth::attempt(['email' => $oldEmail, 'password' => 'Test-user-password-for-deletion-123!']));
        $this->assertStringNotContainsString('PRIVATE-DELETE-TEST', $response->getContent());
        Http::assertNothingSent();
    }

    public function test_reusing_email_creates_a_new_identity_and_never_reuses_reserved_linux_name(): void
    {
        $root = $this->person('admin', 'Root Owner');
        $target = $this->person();
        $email = $target->email;
        $this->actingAs($root)->deleteJson('/api/users/'.$target->id, ['confirm' => true])->assertOk();
        $response = $this->postJson('/api/users', ['name' => 'Christian Winkel', 'email' => $email, 'role' => 'viewer', 'active' => true, 'localLogin' => true, 'password' => 'New-password-for-recreation-123!', 'groups' => [], 'generateSsh' => false])->assertCreated()->assertJsonPath('ssh.username', 'cwi2');
        $this->assertNotSame($target->id, $response->json('id'));
        $this->assertNotSame($target->subject, User::find($response->json('id'))->subject);
        $this->assertSame($target->id, DB::table('ssh_account_names')->where('name', 'cwi')->value('user_id'));
    }

    public function test_deleted_history_blocks_lossy_schema_rollback(): void
    {
        $root = $this->person('admin', 'Root Owner');
        $target = $this->person();
        $this->actingAs($root)->deleteJson('/api/users/'.$target->id, ['confirm' => true])->assertOk();
        $migration = require database_path('migrations/2026_11_18_210453_add_soft_deletes_to_users.php');
        try {
            $migration->down();
            $this->fail('Deleted history lost');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('back-up', $exception->getMessage());
        }
        $this->assertNotNull(User::withTrashed()->findOrFail($target->id)->deleted_at);
    }
}
