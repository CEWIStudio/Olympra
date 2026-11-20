<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\GitlabAccount;
use App\Models\LocalGroup;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LocalIdentityUpgradeTest extends TestCase
{
    public function test_existing_accounts_secrets_and_server_access_survive_a_real_database_upgrade(): void
    {
        $file = storage_path('framework/testing/upgrade-'.bin2hex(random_bytes(8)).'.sqlite');
        File::ensureDirectoryExists(dirname($file));
        File::put($file, '');
        DB::purge('sqlite');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $file]);
        try {
            $old = ['0001_01_01_000000_create_users_table.php', '0001_01_01_000001_create_cache_table.php', '0001_01_01_000002_create_jobs_table.php', '2026_11_16_000001_create_olympra_tables.php', '2026_11_16_183403_add_automation_and_provisioning.php'];
            $this->artisan('migrate', ['--path' => array_map(fn ($name) => 'database/migrations/'.$name, $old), '--force' => true])->assertSuccessful();
            Setting::saveCurrent(Setting::current());
            $password = Hash::make('Upgrade-fixture-password-123!');
            $token = Crypt::encryptString('old-access-token');
            $id = DB::table('users')->insertGetId(['name' => 'Existing operator', 'email' => 'old@example.test', 'password' => $password, 'subject' => 'authentik:old-sub', 'role' => 'operator', 'groups' => json_encode(['existing-team']), 'authentik_token' => $token, 'created_at' => now(), 'updated_at' => now()]);
            $root = DB::table('users')->insertGetId(['name' => 'Root', 'email' => 'breakglass@olympra.local', 'password' => $password, 'subject' => 'local:breakglass', 'role' => 'admin', 'groups' => '[]', 'created_at' => now(), 'updated_at' => now()]);
            $server = ManagedServer::create(['name' => 'Existing host', 'host' => '192.0.2.8', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => ['existing-team'], 'subjects' => ['authentik:old-sub']]);
            $app = Application::create(['server_id' => $server->id, 'user_id' => $id, 'slug' => 'existing', 'project' => 1, 'port' => 20080, 'container_port' => 8080]);
            GitlabAccount::create(['user_id' => $id, 'base' => 'https://gitlab.test', 'token' => 'existing-gitlab-secret', 'username' => 'existing']);
            $builder = VmProvision::create(['user_id' => $id, 'cluster_key' => str_repeat('a', 64), 'vmid' => 100, 'state' => 'queued', 'stage' => 'queued', 'plan' => ['name' => 'old-template', 'kind' => 'template']]);
            DB::table('jobs')->insert(['queue' => 'templates', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
            DB::disconnect('sqlite');
            File::copy($file, $file.'.backup');
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $user = User::findOrFail($id);
            $this->assertSame('authentik:old-sub', $user->subject);
            $this->assertSame('operator', $user->role);
            $this->assertSame(['existing-team'], $user->groups);
            $this->assertSame($password, $user->password);
            $this->assertSame('old-access-token', $user->authentik_token);
            $this->assertTrue($user->managed_locally);
            $this->assertFalse($user->local_login_enabled);
            $this->assertSame('old-sub', $user->authentik_subject);
            $this->assertTrue(User::findOrFail($root)->local_login_enabled);
            $this->assertTrue($server->fresh()->visibleTo($user));
            $this->assertSame($id, $app->fresh()->user_id);
            $this->assertTrue(LocalGroup::where('name', 'existing-team')->exists());
            $this->assertSame('existing-gitlab-secret', GitlabAccount::where('user_id', $id)->sole()->token);
            $this->assertSame('interrupted', $builder->fresh()->state);
            $this->assertDatabaseMissing('jobs', ['queue' => 'templates']);
            config(['database.connections.upgrade_backup' => ['driver' => 'sqlite', 'database' => $file.'.backup', 'prefix' => '', 'foreign_key_constraints' => true]]);
            $backup = DB::connection('upgrade_backup');
            $this->assertSame('ok', $backup->select('PRAGMA integrity_check')[0]->integrity_check);
            $original = $backup->table('users')->where('id', $id)->first();
            $this->assertSame($password, $original->password);
            $this->assertSame('old-access-token', Crypt::decryptString($original->authentik_token));
            $this->assertFalse($backup->getSchemaBuilder()->hasColumn('users', 'managed_locally'));
        } finally {
            DB::disconnect('upgrade_backup');
            DB::disconnect('sqlite');
            File::delete($file, $file.'.backup');
        }
    }
}
