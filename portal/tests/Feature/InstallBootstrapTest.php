<?php

namespace Tests\Feature;

use App\Jobs\RunDeployment;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\User;
use App\Services\Target;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class InstallBootstrapTest extends TestCase
{
    use RefreshDatabase;

    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('e', 32))]);
    }

    private function credentials(): string
    {
        $path = storage_path('framework/bootstrap-test-'.Str::uuid());
        mkdir($path, 0700);
        $this->directories[] = $path;

        return $path.'/breakglass.pending';
    }

    protected function tearDown(): void
    {
        foreach ($this->directories as $path) {
            foreach (glob($path.'/*') as $file) {
                unlink($file);
            }
            rmdir($path);
        }
        parent::tearDown();
    }

    public function test_credentials_survive_a_retry_without_resetting_the_user_or_duplicating_bootstrap_jobs(): void
    {
        Queue::fake([RunDeployment::class]);
        $path = $this->credentials();
        $this->artisan('olympra:install', ['--credentials-file' => $path])->assertSuccessful();
        $content = file_get_contents($path);
        preg_match('/^Wachtwoord: (\S+)$/m', $content, $match);
        $user = User::where('subject', 'local:breakglass')->sole();
        $this->assertTrue(Hash::check($match[1], $user->password));
        $hash = $user->password;
        $this->artisan('olympra:install', ['--credentials-file' => $path])->assertSuccessful();
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertSame($content, file_get_contents($path));
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('managed_servers', 1);
        $this->assertDatabaseCount('deployments', 1);
        Queue::assertPushed(RunDeployment::class, 1);
    }

    public function test_a_credentials_write_failure_does_not_create_an_unrecoverable_admin(): void
    {
        Queue::fake();
        $path = $this->credentials();
        File::partialMock()->shouldReceive('replace')->once()->andThrow(new \RuntimeException('disk full'));
        try {
            Artisan::call('olympra:install', ['--credentials-file' => $path]);
            $this->fail('Credential persistence failure must stop bootstrap.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('disk full', $exception->getMessage());
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertFileDoesNotExist($path);
        Queue::assertNothingPushed();
    }

    public function test_the_hub_remains_visible_and_inventory_can_run_without_allowing_deployments(): void
    {
        Queue::fake([RunDeployment::class]);
        $hub = ManagedServer::create(['name' => 'Lokale deployomgeving — rootless Docker', 'host' => 'host.docker.internal', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        $user = User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin']);

        $this->actingAs($user)->getJson('/api/servers/'.$hub->id)
            ->assertOk()->assertJsonPath('canDeployApps', false)
            ->assertJsonPath('server.name', 'Olympra-hub')->assertJsonPath('server.isHub', true);
        $this->getJson('/api/servers/'.$hub->id.'/coolify')
            ->assertOk()->assertJsonPath('canLink', false);
        $this->postJson('/api/apps', ['serverId' => $hub->id, 'project' => 1, 'slug' => 'demo', 'port' => 20000, 'containerPort' => 80])
            ->assertForbidden();

        $this->postJson('/api/servers/'.$hub->id.'/refresh')->assertAccepted();
        $job = Deployment::sole();
        $this->mock(Target::class)->shouldReceive('run')->once()
            ->withArgs(fn (ManagedServer $server, array $command) => $server->is($hub) && $command === ['action' => 'inventory'])
            ->andReturn(['containers' => []]);
        app()->call([new RunDeployment($job->id), 'handle']);
        $this->assertSame('succeeded', $job->fresh()->state);
        $this->assertSame(['containers' => []], $hub->fresh()->snapshot);
        $this->assertDatabaseCount('applications', 0);

        $queuedDeploy = Deployment::create(['server_id' => $hub->id, 'user_id' => $user->id, 'action' => 'deploy', 'state' => 'queued']);
        app()->call([new RunDeployment($queuedDeploy->id), 'handle']);
        $this->assertSame('failed', $queuedDeploy->fresh()->state);
        $this->assertSame('De Olympra-hub is geen deploymentdoel.', $queuedDeploy->fresh()->result['error']);
    }

    public function test_missing_or_stale_credentials_never_reset_an_existing_admin(): void
    {
        Queue::fake();
        $user = User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin']);
        $hash = $user->password;
        $path = $this->credentials();
        foreach ([null, "Noodaccount: breakglass@olympra.local\nWachtwoord: outdated-secret\n"] as $content) {
            if ($content !== null) {
                file_put_contents($path, $content);
            }
            try {
                Artisan::call('olympra:install', ['--credentials-file' => $path]);
                $this->fail('Missing or stale credentials must fail explicitly.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('niet automatisch gereset', $exception->getMessage());
            }
            $this->assertSame($hash, $user->fresh()->password);
        }
        Queue::assertNothingPushed();
    }

    public function test_failed_local_ssh_check_can_be_retried_with_the_saved_password(): void
    {
        Queue::fake();
        $path = $this->credentials();
        $this->mock(Target::class, function ($mock) {
            $mock->shouldReceive('run')->once()->andThrow(new \RuntimeException('SSH not ready'));
        });
        try {
            Artisan::call('olympra:install', ['--credentials-file' => $path, '--verify-target' => true]);
            $this->fail('The failed SSH check must stop bootstrap.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('SSH not ready', $exception->getMessage());
        }
        $hash = User::where('subject', 'local:breakglass')->sole()->password;
        $saved = file_get_contents($path);
        $this->mock(Target::class, function ($mock) {
            $mock->shouldReceive('run')->once()->withArgs(fn ($server, $payload) => $server->host === 'host.docker.internal' && $payload['action'] === 'inventory')
                ->andReturn(['packages' => [], 'services' => [], 'containers' => [], 'observedAt' => 'fixture']);
        });
        $this->artisan('olympra:install', ['--credentials-file' => $path, '--verify-target' => true])->assertSuccessful();
        $this->assertSame($saved, file_get_contents($path));
        $this->assertSame($hash, User::where('subject', 'local:breakglass')->sole()->password);
        $this->assertSame('fixture', ManagedServer::where('host', 'host.docker.internal')->sole()->snapshot['observedAt']);
        Queue::assertNothingPushed();
    }

    public function test_legacy_local_target_label_is_updated_without_overwriting_a_custom_name(): void
    {
        Queue::fake([RunDeployment::class]);
        $server = ManagedServer::create(['name' => 'Lokale testserver — rootless Docker', 'host' => 'host.docker.internal', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        $path = $this->credentials();
        $this->artisan('olympra:install', ['--credentials-file' => $path])->assertSuccessful();
        $this->assertSame('Olympra-hub', $server->fresh()->name);
        $server->update(['name' => 'My own deployment host']);
        $this->artisan('olympra:install', ['--credentials-file' => $path])->assertSuccessful();
        $this->assertSame('My own deployment host', $server->fresh()->name);
    }
}
