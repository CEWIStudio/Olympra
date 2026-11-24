<?php

namespace Tests\Feature;

use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\TestDatabaseAccess;
use App\Models\User;
use App\Services\TestDatabaseAccessService;
use App\Services\TestDatabaseHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TestDatabaseRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'viewer'): User
    {
        return User::factory()->create([
            'subject' => 'local:'.Str::uuid(),
            'role' => $role,
            'local_login_enabled' => true,
            'managed_locally' => true,
        ]);
    }

    private function databaseHost(): ManagedServer
    {
        $host = ManagedServer::create([
            'name' => 'Test DB', 'host' => '192.168.40.10', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'database_host' => true, 'groups' => [], 'subjects' => [],
        ]);
        Setting::saveCurrent([...Setting::current(), 'databaseHostSetup' => [
            'hostId' => $host->id, 'checked' => true, 'routeConfirmed' => true, 'defaultQuota' => 2,
        ]]);

        return $host;
    }

    public function test_explicit_revocation_blocks_first_database_request(): void
    {
        $this->databaseHost();
        $user = $this->user();
        $this->actingAs($user)->getJson('/api/my-databases')
            ->assertOk()->assertJsonPath('canCreate', true);

        $this->actingAs($this->user('admin'))->putJson('/api/database-host/access/'.$user->id, ['quota' => 0])->assertOk();
        $this->actingAs($user->fresh())->getJson('/api/my-databases')
            ->assertOk()->assertJsonPath('canCreate', false)->assertJsonPath('quota', 0);
        $this->postJson('/api/my-databases', ['label' => 'Test'])->assertForbidden();
        $this->assertDatabaseMissing('test_database_access', ['user_id' => $user->id]);
    }

    public function test_deactivation_completes_and_remote_revocation_retries(): void
    {
        $host = $this->databaseHost();
        $user = $this->user();
        $record = TestDatabaseAccess::create([
            'user_id' => $user->id, 'host_id' => $host->id, 'enabled' => true, 'quota' => 2,
            'credentials' => ['pgadmin' => 'test@example.com', 'pgadminPassword' => 'test-password', 'databases' => []],
        ]);
        $remote = $this->mock(TestDatabaseHost::class);
        $remote->shouldReceive('execute')->once()->andThrow(new \RuntimeException('Gastagent onbereikbaar'));
        $remote->shouldReceive('execute')->once()->andReturnNull();

        $this->actingAs($this->user('admin'))->putJson('/api/users/'.$user->id, [
            'name' => $user->name, 'email' => $user->email, 'role' => 'viewer',
            'active' => false, 'localLogin' => true, 'groups' => [],
        ])->assertOk();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertFalse($record->fresh()->enabled);
        $this->assertTrue((bool) $record->fresh()->revocation_pending);

        $service = app(TestDatabaseAccessService::class);
        $service->retryRevocations();
        $this->assertTrue((bool) $record->fresh()->revocation_pending);
        $service->retryRevocations();
        $this->assertFalse((bool) $record->fresh()->revocation_pending);
    }
}
