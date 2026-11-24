<?php

namespace Tests\Feature;

use App\Jobs\ReconcileSshAccess;
use App\Jobs\RunManagement;
use App\Jobs\SyncSshAccess;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\PersonalSshKeys;
use App\Services\VmManagementTarget;
use App\Services\VmSshAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PersonalSshAccessTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private const PASSWORD = 'Local-password-for-tests-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/olympra-ssh-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        config(['olympra.pending_ssh_directory' => $this->directory]);
        Setting::saveCurrent(Setting::current());
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    private function person(string $role = 'viewer'): User
    {
        return User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'password' => self::PASSWORD, 'local_login_enabled' => true, 'managed_locally' => true]);
    }

    private function pending(User $user): void
    {
        $id = bin2hex(random_bytes(32));
        file_put_contents(app(PersonalSshKeys::class)->path($id), Crypt::encryptString('PRIVATE-TEST-FIXTURE'));
        $user->forceFill(['ssh_username' => 'opuser'.$user->id, 'ssh_public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFAKEtestKey fixture', 'ssh_fingerprint' => 'SHA256:fixture', 'ssh_download_id' => $id, 'ssh_download_expires_at' => now()->addDays(7)])->save();
    }

    public function test_only_owner_can_download_once_after_password_confirmation_over_https(): void
    {
        $user = $this->person();
        $other = $this->person('admin');
        $this->pending($user);
        $this->actingAs($other)->postJson('https://localhost/api/me/ssh-key/download', ['password' => self::PASSWORD, 'userId' => $user->id])->assertGone();
        $this->actingAs($user)->postJson('http://localhost/api/me/ssh-key/download', ['password' => self::PASSWORD])->assertUnprocessable();
        $this->postJson('https://localhost/api/me/ssh-key/download', ['password' => 'wrong'])->assertUnprocessable();
        $this->postJson('https://localhost/api/me/ssh-key/download', ['password' => self::PASSWORD])->assertOk()->assertContent('PRIVATE-TEST-FIXTURE')->assertHeader('content-type', 'application/octet-stream');
        $this->assertStringContainsString('no-store', $this->getJson('/api/me/ssh-key')->headers->get('Cache-Control'));
        $this->postJson('https://localhost/api/me/ssh-key/download', ['password' => self::PASSWORD])->assertGone();
        $this->assertNull($user->fresh()->ssh_download_id);
        $this->assertSame([], glob($this->directory.'/*'));
        $this->assertDatabaseMissing('audit_events', ['object' => 'PRIVATE-TEST-FIXTURE']);
    }

    public function test_expired_and_disabled_accounts_cannot_download(): void
    {
        $user = $this->person();
        $this->pending($user);
        $user->forceFill(['ssh_download_expires_at' => now()->subSecond()])->save();
        $this->actingAs($user)->postJson('https://localhost/api/me/ssh-key/download', ['password' => self::PASSWORD])->assertGone();
        touch(app(PersonalSshKeys::class)->path($user->ssh_download_id), now()->subDays(8)->timestamp);
        $this->artisan('olympra:ssh-keys-prune')->assertSuccessful();
        $this->assertSame([], glob($this->directory.'/*'));
        $user->update(['is_active' => false]);
        $this->postJson('https://localhost/api/me/ssh-key/download', ['password' => self::PASSWORD])->assertForbidden();
    }

    public function test_real_ed25519_key_generation_is_encrypted_and_never_returned_to_admin(): void
    {
        $admin = $this->person('admin');
        $response = $this->actingAs($admin)->postJson('/api/users', ['name' => 'SSH Person', 'email' => 'ssh@example.test', 'role' => 'viewer', 'active' => true, 'localLogin' => true, 'password' => self::PASSWORD, 'groups' => [], 'generateSsh' => true])->assertCreated();
        $user = User::findOrFail($response->json('id'));
        $this->assertStringStartsWith('ssh-ed25519 ', $user->ssh_public_key);
        $this->assertStringStartsWith('SHA256:', $user->ssh_fingerprint);
        $this->assertStringNotContainsString('PRIVATE KEY', $response->getContent());
        $this->assertStringNotContainsString('ssh_download_id', $user->toJson());
        $encrypted = file_get_contents(app(PersonalSshKeys::class)->path($user->ssh_download_id));
        $this->assertStringNotContainsString('PRIVATE KEY', $encrypted);
        $this->assertStringContainsString('BEGIN OPENSSH PRIVATE KEY', Crypt::decryptString($encrypted));
        $this->postJson('/api/users/'.$user->id.'/ssh-key')->assertConflict();
        $this->actingAs($user)->postJson('/api/users/'.$admin->id.'/ssh-key')->assertForbidden();
    }

    public function test_per_vm_sudo_grants_require_admin_and_successful_provisioning(): void
    {
        Queue::fake();
        $admin = $this->person('admin');
        $user = $this->person();
        $this->pending($user);
        $server = ManagedServer::create(['name' => 'test-vm', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        $payload = ['grants' => [['userId' => $user->id, 'sudo' => true]]];
        $this->actingAs($user)->putJson('/api/servers/'.$server->id.'/ssh-access', $payload)->assertForbidden();
        $this->actingAs($admin)->putJson('/api/servers/'.$server->id.'/ssh-access', $payload)->assertUnprocessable();
        VmProvision::create(['user_id' => $admin->id, 'cluster_key' => str_repeat('a', 64), 'vmid' => 100, 'plan' => ['name' => 'test-vm', 'node' => 'pve1'], 'state' => 'succeeded', 'stage' => 'ready', 'server_id' => $server->id]);
        $this->putJson('/api/servers/'.$server->id.'/ssh-access', $payload)->assertUnprocessable();
        $user->update(['role' => 'operator']);
        $server->update(['subjects' => [$user->subject]]);
        $this->putJson('/api/servers/'.$server->id.'/ssh-access', [])->assertAccepted();
        $this->assertTrue($server->fresh()->ssh_access[0]['sudo']);
        $payload['grants'][0]['sudo'] = false;
        $this->putJson('/api/servers/'.$server->id.'/ssh-access', $payload)->assertUnprocessable();
        $this->assertTrue($server->fresh()->ssh_access[0]['sudo']);
        $this->assertSame('queued', $server->fresh()->ssh_sync_state);
        Queue::assertPushed(RunManagement::class, 1);
        $run = ManagementRun::latest()->firstOrFail();
        $this->assertStringNotContainsString('PRIVATE-TEST-FIXTURE', json_encode($run->plan));
        $this->putJson('/api/servers/'.$server->id.'/ssh-access', ['grants' => []])->assertUnprocessable();
    }

    public function test_worker_does_not_claim_success_after_remote_failure_or_revoked_admin(): void
    {
        $admin = $this->person('admin');
        $server = ManagedServer::create(['name' => 'vm', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [], 'ssh_access' => []]);
        $access = \Mockery::mock(VmSshAccess::class);
        $access->shouldReceive('queue')->once()->andThrow(new \RuntimeException('sensitive diagnostic'));
        (new SyncSshAccess($server->id, $admin->id))->handle($access);
        $this->assertSame('failed', $server->fresh()->ssh_sync_state);
        $admin->update(['is_active' => false]);
        (new SyncSshAccess($server->id, $admin->id))->handle($access);
        $this->assertSame('failed', $server->fresh()->ssh_sync_state);
    }

    public function test_old_job_cannot_mark_newer_acl_revision_as_applied(): void
    {
        $admin = $this->person('admin');
        $server = ManagedServer::create(['name' => 'vm', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [], 'ssh_access' => [], 'ssh_sync_revision' => 1]);
        $access = \Mockery::mock(VmSshAccess::class);
        $access->shouldReceive('queue')->once()->andReturnUsing(function () use ($server): string {
            $server->update(['ssh_sync_revision' => 2, 'ssh_sync_state' => 'queued']);

            return 'queued';
        });
        (new SyncSshAccess($server->id, $admin->id))->handle($access);
        $this->assertSame('queued', $server->fresh()->ssh_sync_state);
    }

    public function test_key_replacement_invalidates_pending_download_and_queues_linked_vms(): void
    {
        Queue::fake();
        $admin = $this->person('admin');
        $user = $this->person();
        $this->pending($user);
        $oldPath = app(PersonalSshKeys::class)->path($user->ssh_download_id);
        $server = ManagedServer::create(['name' => 'vm', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [], 'ssh_access' => [['userId' => $user->id, 'sudo' => false]]]);
        $this->actingAs($admin)->postJson('/api/users/'.$user->id.'/ssh-key', ['replace' => true])->assertCreated();
        $this->assertFileDoesNotExist($oldPath);
        $this->assertNotSame($user->ssh_public_key, $user->fresh()->ssh_public_key);
        Queue::assertPushed(ReconcileSshAccess::class);
    }

    public function test_disabled_user_revokes_vm_access_through_a_queued_task(): void
    {
        Queue::fake();
        $admin = $this->person('admin');
        $user = $this->person();
        $this->pending($user);
        $server = ManagedServer::create(['name' => 'vm', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [], 'ssh_access' => [['userId' => $user->id, 'sudo' => true]]]);
        $this->actingAs($admin)->putJson('/api/users/'.$user->id, ['name' => $user->name, 'email' => $user->email, 'role' => 'viewer', 'active' => false, 'localLogin' => true, 'groups' => []])->assertOk();
        Queue::assertPushed(ReconcileSshAccess::class);
    }

    public function test_existing_vm_sync_checks_cluster_resource_and_pinned_host_key_before_writing(): void
    {
        $admin = $this->person('admin');
        $user = $this->person();
        $this->pending($user);
        $key = $user->ssh_public_key;
        config(['olympra.ssh_directory' => $this->directory]);
        file_put_contents($this->directory.'/known_hosts', '192.0.2.20 '.$key."\n");
        Setting::saveCurrent([...Setting::current(), 'proxmox' => ['url' => 'https://pve.example:8006', 'tokenId' => 'fixture@pve!test', 'tokenSecret' => 'fixture-secret']]);
        $server = ManagedServer::create(['name' => 'vm', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [], 'ssh_access' => [['userId' => $user->id, 'sudo' => false]]]);
        VmProvision::create(['user_id' => $admin->id, 'server_id' => $server->id, 'vmid' => 100, 'cluster_key' => hash('sha256', 'https://pve.example:8006'), 'state' => 'succeeded', 'stage' => 'ready', 'plan' => ['name' => 'vm', 'node' => 'pve1']]);
        $trusted = false;
        Http::fake(function ($request) use (&$trusted, $key) {
            $url = parse_url($request->url(), PHP_URL_PATH);
            $value = match (true) {
                str_ends_with($url, '/cluster/resources') => [['type' => 'qemu', 'vmid' => 100, 'name' => 'vm', 'node' => 'pve1', 'status' => 'running']],
                str_ends_with($url, '/agent/file-read') => ['content' => $trusted ? $key : 'ssh-ed25519 DIFFERENT-HOST fixture'],
                str_ends_with($url, '/agent/exec') => ['pid' => 42],
                str_ends_with($url, '/agent/exec-status') => ['exited' => true, 'exitcode' => 0],
                default => throw new \RuntimeException('Unexpected Proxmox request'),
            };

            return Http::response(['data' => $value]);
        });
        try {
            app(VmManagementTarget::class)->inspect($server, true);
            $this->fail('Wrong VM host key was accepted');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $trusted = true;
        app(VmManagementTarget::class)->inspect($server, true);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_ssh_schema_upgrade_preserves_existing_users_and_servers(): void
    {
        $user = $this->person();
        $server = ManagedServer::create(['name' => 'existing', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => ['existing-group'], 'subjects' => [$user->subject], 'snapshot' => ['containers' => []]]);
        $migration = require database_path('migrations/2026_11_17_115112_add_personal_ssh_access.php');
        $migration->down();
        $migration->up();
        $this->assertSame($user->subject, $user->fresh()->subject);
        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertSame('viewer', $user->fresh()->role);
        $this->assertNull($user->fresh()->ssh_public_key);
        $this->assertSame(['existing-group'], $server->fresh()->groups);
        $this->assertSame([$user->subject], $server->fresh()->subjects);
        $this->assertSame(['containers' => []], $server->fresh()->snapshot);
        $this->assertSame(0, $server->fresh()->ssh_sync_revision);
    }
}
