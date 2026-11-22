<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SystemPathsTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir().'/olympra-paths-'.Str::uuid().'.json';
        config(['olympra.layout_file' => $this->file]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    private function actor(string $role = 'admin'): User
    {
        return User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'managed_locally' => true, 'local_login_enabled' => true]);
    }

    public function test_paths_are_only_visible_to_super_users_and_cannot_be_changed_through_http(): void
    {
        $this->getJson('/api/system/paths')->assertUnauthorized();
        $this->actingAs($this->actor('operator'))->getJson('/api/system/paths')->assertForbidden();
        $this->actingAs($this->actor('viewer'))->getJson('/api/system/paths')->assertForbidden();
        $this->actingAs($this->actor());
        file_put_contents($this->file, json_encode(['root' => '/srv/olympra', 'application' => '/srv/olympra',
            'storage' => '/srv/olympra/storage/olympra', 'coolifyStorage' => '/srv/olympra/storage/coolify',
            'ssh' => '/srv/olympra/storage/olympra/.ssh', 'stacks' => '/srv/olympra/stacks', 'secret' => 'must-not-return']));
        $response = $this->getJson('/api/system/paths')->assertOk()->assertJsonPath('root', '/srv/olympra')->assertJsonPath('migrationRequired', false);
        $this->assertStringNotContainsString('must-not-return', $response->getContent());
        $this->postJson('/api/system/paths', ['root' => '/other'])->assertStatus(405);
        $this->assertSame('/srv/olympra', json_decode(file_get_contents($this->file), true)['root']);
    }

    public function test_vm_defaults_are_separate_authorized_and_reject_unsafe_roots(): void
    {
        $this->getJson('/api/system/vm-paths')->assertUnauthorized();
        $this->actingAs($this->actor('operator'))->putJson('/api/system/vm-paths', ['root' => '/srv/dse'])->assertForbidden();
        $this->actingAs($this->actor())->getJson('/api/system/vm-paths')->assertOk()->assertJsonPath('root', '/srv/olympra');
        $this->putJson('/api/system/vm-paths', ['root' => '/srv/dse'])->assertOk()->assertJsonPath('apps', '/srv/dse/apps');
        foreach (['/etc', '/srv', '/srv/../etc', '/srv/dse/apps', '/srv/dse;id', '/srv/DSE'] as $root) {
            $this->putJson('/api/system/vm-paths', ['root' => $root])->assertUnprocessable();
        }
        $this->getJson('/api/system/vm-paths')->assertOk()->assertJsonPath('root', '/srv/dse');
        $this->assertFileDoesNotExist($this->file);
    }

    public function test_legacy_installations_are_identified_and_missing_or_invalid_metadata_is_not_presented_as_configured(): void
    {
        $this->actingAs($this->actor())->getJson('/api/system/paths')->assertStatus(503);
        file_put_contents($this->file, json_encode(['root' => '/srv/olympra', 'application' => '/opt/olympra',
            'storage' => '/var/lib/olympra', 'coolifyStorage' => '/var/lib/olympra-coolify', 'ssh' => '/var/lib/olympra/.ssh', 'stacks' => '/srv/olympra/stacks']));
        $this->getJson('/api/system/paths')->assertOk()->assertJsonPath('application', '/opt/olympra')->assertJsonPath('migrationRequired', true);
        file_put_contents($this->file, '{broken');
        $this->getJson('/api/system/paths')->assertStatus(503);
    }
}
