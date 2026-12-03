<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Jobs\RunInfrastructure;
use App\Models\Application;
use App\Models\InfrastructureRun;
use App\Models\KumaMonitor;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\TestDatabaseAccess;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\Identity;
use App\Services\KumaSocket;
use App\Services\OpenTofuConfiguration;
use App\Services\OpenTofuRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Process\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OpenTofuTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/olympra-tofu-test-'.Str::uuid();
        config(['olympra.tofu_directory' => $this->directory, 'app.key' => 'base64:'.base64_encode(str_repeat('t', 32))]);
        $this->withoutMiddleware(RefreshIdentity::class);
        Queue::fake([RunInfrastructure::class]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function environment(): array
    {
        Setting::saveCurrent([...Setting::current(), 'proxmox' => ['url' => 'https://pve.example.test:8006', 'tokenId' => 'hub@pve!test', 'tokenSecret' => 'PRIVATE-TOKEN-FIXTURE']]);
        $user = User::factory()->create(['subject' => 'local:test', 'role' => 'admin']);
        $server = ManagedServer::create(['name' => 'web-01', 'host' => '192.0.2.50', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        $id = (string) Str::uuid();
        $desired = app(OpenTofuConfiguration::class)->initial(['name' => 'web-01', 'node' => 'pve1', 'sourceNode' => 'pve1', 'template' => 9000, 'vmid' => 101,
            'storage' => 'local-lvm', 'cores' => 2, 'memory' => 2048, 'diskGiB' => 20, 'bridge' => 'vmbr0'], ['scsi0' => 'local-lvm:vm-9000-disk-0,size=10G'], $id, 'ssh-ed25519 AAAATEST public-only');
        $row = VmProvision::create(['id' => $id, 'server_id' => $server->id, 'user_id' => $user->id, 'vmid' => 101, 'cluster_key' => hash('sha256', 'https://pve.example.test:8006'),
            'state' => 'succeeded', 'stage' => 'ready', 'plan' => ['engine' => 'opentofu', 'infrastructure' => $desired, 'name' => 'web-01', 'node' => 'pve1']]);
        Http::fake(['*/cluster/resources' => Http::response(['data' => [['type' => 'qemu', 'vmid' => 101, 'node' => 'pve1', 'name' => 'web-01']]]),
            '*/qemu/101/config' => Http::response(['data' => ['smbios1' => 'uuid='.$id]])]);

        return [$user, $server, $row, $desired];
    }

    private function change(array $before, array $after, array $actions = ['update']): array
    {
        return ['format_version' => '1.2', 'resource_changes' => [['address' => 'proxmox_virtual_environment_vm.managed', 'mode' => 'managed', 'change' => ['before' => $before, 'after' => $after, 'actions' => $actions]]]];
    }

    public function test_retirement_checks_identity_and_waits_for_proxmox_then_removes_the_owned_monitor(): void
    {
        [$admin, $server, $row, $desired] = $this->environment();
        Setting::saveCurrent([...Setting::current(), 'kuma' => ['enabled' => true, 'controlToken' => 'kuma-test-token'],
            'databaseHostSetup' => ['hostId' => $server->id, 'checked' => true]]);
        $server->update(['kuma_monitor_id' => 25, 'database_host' => true]);
        TestDatabaseAccess::create(['user_id' => $admin->id, 'host_id' => $server->id, 'quota' => 1, 'enabled' => true, 'credentials' => []]);
        KumaMonitor::create(['id' => 25, 'server_id' => $server->id, 'name' => 'web-01', 'type' => 'port']);
        $socket = $this->mock(KumaSocket::class);
        $socket->monitors = [25 => ['name' => 'web-01 [olympra:'.$server->id.']', 'type' => 'port', 'hostname' => $server->host, 'port' => 22]];
        $socket->shouldReceive('authenticate')->once()->with('kuma-test-token');
        $socket->shouldReceive('awaitMonitorList')->once();
        $socket->shouldReceive('call')->once()->with('deleteMonitor', [25])->andReturn(['ok' => true]);
        $socket->shouldReceive('close')->once();

        $removed = false;
        $stopped = false;
        $rejected = true;
        $taskFailed = false;
        $uuid = (string) Str::uuid();
        $protected = true;
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$removed, &$stopped, &$rejected, &$taskFailed, &$uuid, &$protected) {
            if (str_ends_with($request->url(), '/cluster/resources')) {
                return Http::response(['data' => $removed ? [] : [['type' => 'qemu', 'vmid' => 101, 'node' => 'pve1', 'name' => 'web-01', 'status' => $stopped ? 'stopped' : 'running']]]);
            }
            if (str_ends_with($request->url(), '/qemu/101/config')) {
                if ($request->method() === 'PUT') {
                    $protected = (bool) $request['protection'];
                }
                return Http::response(['data' => ['smbios1' => 'uuid='.$uuid, 'protection' => (int) $protected]]);
            }
            if (str_ends_with($request->url(), '/qemu/101/status/shutdown')) {
                $this->assertSame(0, $request['forceStop']);
                return Http::response(['data' => 'UPID:pve1:shutdown']);
            }
            if ($request->method() === 'DELETE' && str_ends_with($request->url(), '/qemu/101')) {
                $this->assertSame('', $request->body());
                return $rejected ? Http::response([], 403) : Http::response(['data' => 'UPID:pve1:test']);
            }
            if (str_contains($request->url(), '/tasks/') && str_ends_with($request->url(), '/status')) {
                if (str_contains(rawurldecode($request->url()), 'UPID:pve1:shutdown')) {
                    return Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'ERROR']]);
                }
                return Http::response(['data' => $taskFailed ? ['status' => 'stopped', 'exitstatus' => 'ERROR'] : ($removed ? ['status' => 'stopped', 'exitstatus' => 'OK'] : ['status' => 'running'])]);
            }
        });

        $path = '/api/servers/'.$server->id.'/retirement';
        $input = ['mode' => 'delete', 'confirmation' => '101'];
        $this->actingAs(User::factory()->create(['role' => 'viewer']))->postJson($path, $input)->assertForbidden();
        $this->actingAs($admin)->getJson($path)->assertOk()->assertJsonPath('state', 'running');
        $this->postJson($path, [...$input, 'confirmation' => '102'])->assertUnprocessable();
        $this->postJson($path, $input)->assertConflict();
        $stopped = true;
        $this->postJson($path, $input)->assertConflict();
        $uuid = $desired['uuid'];
        $stopped = false;
        $this->postJson($path, $input)->assertOk()->assertJsonPath('phase', 'shutdown');
        $this->assertTrue($protected);
        $this->postJson($path, $input)->assertConflict();
        $this->assertNull($server->fresh()->retiring_at);
        $stopped = true;

        $app = Application::create(['server_id' => $server->id, 'user_id' => $admin->id, 'slug' => 'blocked', 'project' => 1, 'port' => 20000, 'container_port' => 80]);
        $this->postJson($path, $input)->assertConflict();
        $app->delete();
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');

        $this->postJson($path, $input)->assertUnprocessable();
        $this->assertTrue($protected);
        $this->assertNull($server->fresh()->retiring_at);
        $rejected = false;
        $this->postJson($path, $input)->assertOk()->assertJsonPath('state', 'pending');
        $taskFailed = true;
        $this->postJson($path, ['mode' => 'cancel', 'confirmation' => '101'])->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertNull($server->fresh()->retiring_at);
        $taskFailed = false;
        $this->postJson($path, $input)->assertOk()->assertJsonPath('state', 'pending');
        $this->postJson('/api/monitoring/servers/'.$server->id.'/register')->assertConflict();
        $this->postJson($path, $input)->assertTooManyRequests();
        $this->travel(61)->seconds();
        $this->postJson($path, $input)->assertOk()->assertJsonPath('state', 'pending');
        $this->assertNotNull($server->fresh()->retiring_at);
        $this->assertDatabaseHas('kuma_monitors', ['id' => 25]);
        $this->assertDatabaseHas('test_database_access', ['host_id' => $server->id]);
        $removed = true;
        $this->postJson($path, $input)->assertOk()->assertJsonPath('state', 'complete');
        $this->assertSoftDeleted($server);
        $this->assertSame('retired', $row->fresh()->state);
        $this->assertDatabaseMissing('kuma_monitors', ['id' => 25]);
        $this->assertDatabaseMissing('test_database_access', ['host_id' => $server->id]);
        $this->assertArrayNotHasKey('databaseHostSetup', Setting::current());
        $this->assertDatabaseHas('audit_events', ['object' => $server->id, 'action' => 'vm.retirement.completed']);
        $this->assertCount(3, Http::recorded(fn ($request) => $request->method() === 'DELETE'));
    }

    public function test_missing_vm_requires_explicit_cleanup_and_never_submits_delete(): void
    {
        [$admin, $server, $row] = $this->environment();
        $row->update(['plan' => ['node' => 'pve1', 'name' => 'web-01']]);
        $missing = false;
        Http::swap(new HttpFactory);
        $free = false;
        Http::fake(function ($request) use (&$missing, &$free) {
            if (str_contains($request->url(), '/cluster/nextid')) {
                return Http::response(['data' => $free ? 101 : 102]);
            }
            return Http::response(['data' => $missing ? [] : [['type' => 'qemu', 'vmid' => 101, 'node' => 'pve1', 'name' => 'web-01', 'status' => 'stopped']]]);
        });
        $path = '/api/servers/'.$server->id.'/retirement';
        $this->actingAs($admin)->getJson('/api/servers/'.$server->id.'/infrastructure')->assertOk()
            ->assertJsonPath('managed', false)->assertJsonPath('canRetire', true);
        $this->getJson($path)->assertOk()->assertJsonPath('state', 'stopped')->assertJsonPath('canDeleteGuest', false);
        $this->postJson($path, ['mode' => 'delete', 'confirmation' => '101'])->assertConflict();
        $this->postJson($path, ['mode' => 'cleanup', 'confirmation' => '101'])->assertConflict();
        $missing = true;
        $this->getJson($path)->assertOk()->assertJsonPath('state', 'missing');
        $this->postJson($path, ['mode' => 'delete', 'confirmation' => '101'])->assertConflict();
        $this->postJson($path, ['mode' => 'cleanup', 'confirmation' => '101'])->assertConflict();
        $free = true;
        $this->postJson($path, ['mode' => 'cleanup', 'confirmation' => '101'])->assertOk()->assertJsonPath('state', 'complete');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertSoftDeleted($server);
        $this->assertSame('retired', $row->fresh()->state);
    }

    public function test_plan_requires_admin_and_explicit_apply_and_preserves_existing_vm_ownership(): void
    {
        [$admin, $server, $row] = $this->environment();
        $input = ['cores' => 4, 'memory' => 4096, 'diskGiB' => 30, 'started' => true];
        $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/servers/'.$server->id.'/infrastructure')->assertForbidden();
        $this->postJson('/api/servers/'.$server->id.'/infrastructure/plan', $input)->assertForbidden();
        $this->actingAs($admin)->postJson('/api/servers/'.$server->id.'/infrastructure/plan', [...$input, 'diskGiB' => 8])->assertUnprocessable();
        $runId = $this->postJson('/api/servers/'.$server->id.'/infrastructure/plan', $input)->assertAccepted()->json('id');
        Queue::assertPushed(RunInfrastructure::class, fn ($job) => ! $job->apply && $job->queue === 'provisioning');
        $this->assertSame(2, $row->fresh()->plan['infrastructure']['cores']);
        $this->postJson('/api/servers/'.$server->id.'/infrastructure/'.$runId.'/apply', ['confirm' => true])->assertConflict();
        $this->postJson('/api/servers/'.$server->id.'/infrastructure/plan', $input)->assertConflict();
        $this->assertStringNotContainsString('public-only', DB::table('infrastructure_runs')->where('id', $runId)->value('desired'));
        $response = $this->getJson('/api/servers/'.$server->id.'/infrastructure')->assertOk()->getContent();
        $this->assertStringNotContainsString('PRIVATE-TOKEN-FIXTURE', $response);
        $this->assertStringNotContainsString('public-only', $response);
        $plan = $row->plan;
        unset($plan['engine']);
        $row->update(['plan' => $plan]);
        $this->getJson('/api/servers/'.$server->id.'/infrastructure')->assertJsonPath('managed', false);
        $this->postJson('/api/servers/'.$server->id.'/infrastructure/plan', $input)->assertConflict();
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_plan_then_confirmed_apply_uses_exact_saved_plan_and_rechecks_identity_and_credentials(): void
    {
        [$user, $server, $row] = $this->environment();
        $runId = $this->actingAs($user)->postJson('/api/servers/'.$server->id.'/infrastructure/plan', ['cores' => 4, 'memory' => 4096, 'diskGiB' => 30, 'started' => false])->assertAccepted()->json('id');
        $runner = $this->partialMock(OpenTofuRunner::class);
        $runner->shouldReceive('plan')->once()->andReturn(['summary' => ['action' => 'update', 'changes' => [['field' => 'cores', 'before' => 2, 'after' => 4]]], 'hash' => str_repeat('a', 64)]);
        (new RunInfrastructure($runId, false))->handle($runner, app(Identity::class));
        $this->assertSame('ready', InfrastructureRun::find($runId)->state);
        $this->postJson('/api/servers/'.$server->id.'/infrastructure/'.$runId.'/apply', [])->assertUnprocessable();
        $this->postJson('/api/servers/'.$server->id.'/infrastructure/'.$runId.'/apply', ['confirm' => true])->assertAccepted();
        $this->postJson('/api/servers/'.$server->id.'/infrastructure/'.$runId.'/apply', ['confirm' => true])->assertConflict();
        $runner->shouldReceive('apply')->once()->withArgs(fn ($provision, $desired, $id, $hash) => $id === $runId && $desired['cores'] === 4 && ! $desired['started'] && $hash === str_repeat('a', 64));
        (new RunInfrastructure($runId, true))->handle($runner, app(Identity::class));
        $this->assertSame('succeeded', InfrastructureRun::find($runId)->state);
        $this->assertSame(4, $row->fresh()->plan['infrastructure']['cores']);
        (new RunInfrastructure($runId, true))->handle($runner, app(Identity::class));
    }

    public function test_expired_plan_changed_connection_and_revoked_admin_cannot_apply(): void
    {
        [$user, $server, $row, $desired] = $this->environment();
        $run = InfrastructureRun::create(['provision_id' => $row->id, 'user_id' => $user->id, 'desired' => $desired, 'state' => 'ready',
            'connection_key' => app(OpenTofuRunner::class)->connectionKey(), 'plan_hash' => str_repeat('a', 64), 'expires_at' => now()->subSecond()]);
        $this->actingAs($user)->postJson('/api/servers/'.$server->id.'/infrastructure/'.$run->id.'/apply', ['confirm' => true])->assertConflict();
        $run->update(['expires_at' => now()->addMinute(), 'connection_key' => str_repeat('b', 64)]);
        $this->postJson('/api/servers/'.$server->id.'/infrastructure/'.$run->id.'/apply', ['confirm' => true])->assertConflict();
        $run->update(['state' => 'queued']);
        $user->update(['role' => 'viewer']);
        $runner = $this->mock(OpenTofuRunner::class);
        $runner->shouldNotReceive('apply');
        (new RunInfrastructure($run->id, true))->handle($runner, app(Identity::class));
        $this->assertSame('failed', $run->fresh()->state);
    }

    public function test_destructive_and_unexpected_changes_are_rejected_and_summary_contains_only_allowed_values(): void
    {
        $configuration = app(OpenTofuConfiguration::class);
        $before = ['cpu' => [['cores' => 2]], 'memory' => [['dedicated' => 2048]], 'disk' => [['size' => 20]], 'started' => true];
        $after = [...$before, 'cpu' => [['cores' => 4]]];
        $this->assertSame([['field' => 'cores', 'before' => 2, 'after' => 4]], $configuration->summary($this->change($before, $after), false)['changes']);
        foreach ([['delete'], ['delete', 'create'], ['create'], ['read']] as $actions) {
            try {
                $configuration->summary($this->change($before, $after, $actions), false);
                $this->fail('Unsafe actions accepted');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        foreach ([[...$after, 'disk' => [['size' => 10]]], [...$after, 'name' => 'different'], [...$after, 'disk' => [['size' => 20, 'datastore_id' => 'other']]], [...$after, 'cpu' => [['cores' => 4, 'type' => 'host']]]] as $unsafe) {
            try {
                $configuration->summary($this->change($before, $unsafe), false);
                $this->fail('Unsafe drift accepted');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
    }

    public function test_hcl_interpolation_in_public_key_comments_is_always_literal_data(): void
    {
        [, , , $desired] = $this->environment();
        $desired['publicKey'] .= ' ${file("/private/file")} %{if true}';
        $document = app(OpenTofuConfiguration::class)->document($desired);
        $key = $document['resource']['proxmox_virtual_environment_vm']['managed']['initialization']['user_account']['keys'][0];
        $this->assertStringContainsString('$${file("/private/file")}', $key);
        $this->assertStringContainsString('%%{if true}', $key);
    }

    public function test_vm_description_does_not_replace_the_proxmox_name(): void
    {
        [, , , $desired] = $this->environment();
        $configuration = app(OpenTofuConfiguration::class);
        $resource = $configuration->document($desired)['resource']['proxmox_virtual_environment_vm']['managed'];
        $this->assertArrayNotHasKey('description', $resource);

        $resource = $configuration->document([...$desired, 'description' => 'CEM - Test Omgeving'])['resource']['proxmox_virtual_environment_vm']['managed'];
        $this->assertSame('web-01', $resource['name']);
        $this->assertSame('CEM - Test Omgeving', $resource['description']);
    }

    public function test_missing_state_never_runs_apply_and_process_output_does_not_leak(): void
    {
        [, , $row, $desired] = $this->environment();
        Process::fake();
        try {
            app(OpenTofuRunner::class)->plan($row, $desired, (string) Str::uuid());
            $this->fail();
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        Process::assertNothingRan();
        Process::fake(['*' => Process::result(errorOutput: 'PRIVATE-TOKEN-FIXTURE', exitCode: 1)]);
        try {
            app(OpenTofuRunner::class)->create($row, $desired);
            $this->fail();
        } catch (HttpException $exception) {
            $this->assertStringNotContainsString('PRIVATE-TOKEN-FIXTURE', $exception->getMessage());
        }
        $this->assertStringNotContainsString('PRIVATE-TOKEN-FIXTURE', file_get_contents($this->directory.'/'.$row->id.'/main.tf.json'));
        Process::assertRan(fn ($process) => is_array($process->command) && ! str_contains(implode(' ', $process->command), 'PRIVATE-TOKEN-FIXTURE') && $process->environment['PROXMOX_VE_INSECURE'] === 'false' && str_contains($process->environment['TF_ENCRYPTION'], 'enforced = true'));
    }

    public function test_changed_plan_and_wrong_vm_identity_are_rejected_without_any_write(): void
    {
        [, , $row, $desired] = $this->environment();
        $directory = $this->directory.'/'.$row->id;
        mkdir($directory, 0700, true);
        $runId = (string) Str::uuid();
        file_put_contents($directory.'/terraform.tfstate', 'encrypted-state-fixture');
        file_put_contents($directory.'/'.$runId.'.tfplan', 'changed-plan');
        Process::fake();
        try {
            app(OpenTofuRunner::class)->apply($row, $desired, $runId, hash('sha256', 'original-plan'));
            $this->fail('Changed plan applied');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        Process::assertNothingRan();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*/cluster/resources' => Http::response(['data' => [['type' => 'qemu', 'vmid' => 101, 'node' => 'pve1', 'name' => 'web-01']]]),
            '*/config' => Http::response(['data' => ['smbios1' => 'uuid='.Str::uuid()]])]);
        try {
            app(OpenTofuRunner::class)->assertOwnership($row);
            $this->fail('Different VM adopted');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_rollback_preserves_infrastructure_history_and_existing_vm_records(): void
    {
        [$user, , $row, $desired] = $this->environment();
        InfrastructureRun::create(['provision_id' => $row->id, 'user_id' => $user->id, 'state' => 'failed', 'desired' => $desired]);
        $migration = require database_path('migrations/2026_11_18_081309_create_infrastructure_runs_table.php');
        try {
            $migration->down();
            $this->fail('History removed');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('back-up', $exception->getMessage());
        }
        $this->assertDatabaseCount('infrastructure_runs', 1);
        $this->assertDatabaseHas('vm_provisions', ['id' => $row->id]);
    }

    public function test_real_pinned_opentofu_and_provider_validate_generated_configuration_without_proxmox_access(): void
    {
        $binary = getenv('OLYMPRA_TEST_TOFU');
        $mirror = getenv('OLYMPRA_TEST_TOFU_MIRROR');
        if (! $binary || ! $mirror) {
            $this->markTestSkipped('Set OLYMPRA_TEST_TOFU and OLYMPRA_TEST_TOFU_MIRROR for real offline provider validation.');
        }
        [, , , $desired] = $this->environment();
        mkdir($this->directory, 0700, true);
        file_put_contents($this->directory.'/main.tf.json', json_encode(app(OpenTofuConfiguration::class)->document($desired)));
        copy(resource_path('opentofu/provider.lock.hcl'), $this->directory.'/.terraform.lock.hcl');
        file_put_contents($this->directory.'/tofu.rc', "provider_installation {\n filesystem_mirror {\n path = ".json_encode(str_replace('\\', '/', $mirror), JSON_UNESCAPED_SLASHES)."\n }\n}\n");
        $environment = ['TF_CLI_CONFIG_FILE' => $this->directory.'/tofu.rc', 'CHECKPOINT_DISABLE' => '1',
            'TF_ENCRYPTION' => "key_provider \"pbkdf2\" \"test\" { passphrase = \"offline-only-test-passphrase\" }\nmethod \"aes_gcm\" \"test\" { keys = key_provider.pbkdf2.test }\nstate { method = method.aes_gcm.test }\nplan { method = method.aes_gcm.test }\n"];
        foreach ([['init', '-backend=false', '-input=false', '-lockfile=readonly'], ['validate', '-no-color']] as $arguments) {
            $result = Process::path($this->directory)->env($environment)->timeout(90)->run([$binary, ...$arguments]);
            $this->assertTrue($result->successful(), $result->output().$result->errorOutput());
        }

    }

    public function test_real_opentofu_encrypts_state_and_plan_with_the_runner_environment(): void
    {
        $binary = getenv('OLYMPRA_TEST_TOFU');
        if (! $binary) {
            $this->markTestSkipped('Set OLYMPRA_TEST_TOFU for real encryption verification.');
        }
        [, , $row, $desired] = $this->environment();
        $environment = [];
        Process::fake(['*' => Process::result(exitCode: 1)]);
        try {
            app(OpenTofuRunner::class)->create($row, $desired);
        } catch (\Throwable) {
        }
        Process::assertRan(function ($process) use (&$environment): bool {
            $environment = $process->environment;

            return true;
        });
        Process::swap(new Factory);
        $directory = $this->directory.'/crypto';
        mkdir($directory, 0700);
        $environment['TF_DATA_DIR'] = $directory.'/.terraform';
        file_put_contents($directory.'/main.tf.json', json_encode(['terraform' => ['encryption' => ['state' => ['enforced' => true], 'plan' => ['enforced' => true]]],
            'resource' => ['terraform_data' => ['probe' => ['input' => 'STATE-ENCRYPTION-TEST-ONLY']]]]));
        foreach ([['init', '-input=false'], ['plan', '-out=probe.tfplan', '-input=false'], ['apply', '-input=false', 'probe.tfplan']] as $arguments) {
            $result = Process::path($directory)->env($environment)->timeout(60)->run([$binary, ...$arguments]);
            $this->assertTrue($result->successful(), $result->output().$result->errorOutput());
        }
        foreach (['terraform.tfstate', 'probe.tfplan'] as $filename) {
            $data = file_get_contents($directory.'/'.$filename);
            $this->assertStringNotContainsString('STATE-ENCRYPTION-TEST-ONLY', $data);
            $this->assertStringContainsString('encrypted_data', $data);
        }
        $result = Process::path($directory)->env($environment)->timeout(60)->run([$binary, 'show', '-json']);
        $this->assertTrue($result->successful());
        $this->assertStringContainsString('STATE-ENCRYPTION-TEST-ONLY', $result->output());
        $environment['TF_ENCRYPTION'] = str_replace('passphrase = "', 'passphrase = "wrong-key-', $environment['TF_ENCRYPTION']);
        $result = Process::path($directory)->env($environment)->timeout(60)->run([$binary, 'show', '-json']);
        $this->assertFalse($result->successful());
    }
}
