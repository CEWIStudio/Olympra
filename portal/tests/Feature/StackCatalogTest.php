<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\GitlabAccount;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Services\CentralDatabase;
use App\Services\CentralDatabaseConnection;
use App\Services\CoolifyClient;
use App\Services\StackCatalog;
use App\Services\StackResources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StackCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Setting::saveCurrent([...Setting::current(), 'gitlabUrl' => 'https://gitlab.example.test',
            'coolify' => ['enabled' => true, 'token' => 'fixture', 'installation' => str_repeat('a', 64)]]);
    }

    private function actor(string $role = 'viewer'): User
    {
        return User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'groups' => [], 'managed_locally' => true, 'local_login_enabled' => true, 'is_active' => true]);
    }

    private function stack(User $owner, string $profile = 'laravel', string $mode = 'stack'): Application
    {
        $server = ManagedServer::create(['name' => 'host', 'host' => '192.0.2.20', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [],
            'coolify' => ['state' => 'ready', 'origin' => app(CoolifyClient::class)->origin(), 'environment' => 'test']]);

        return Application::create(['user_id' => $owner->id, 'server_id' => $server->id, 'slug' => 'demo', 'project' => 42,
            'port' => 20080, 'container_port' => 8080, 'engine' => 'coolify', 'provider_data' => ['buildPack' => 'dockercompose', 'catalog' => $profile, 'databaseMode' => $mode,
                'resources' => ['memoryMiB' => 1536, 'cpus' => 2.0, 'pids' => 384], ...app(StackCatalog::class)->credentials($profile, $mode, 'demo')]]);
    }

    private function central(string $engine = 'mysql'): array
    {
        $data = ['enabled' => true, 'engine' => $engine, 'host' => 'db.example.test', 'port' => $engine === 'mysql' ? 3306 : 5432,
            'username' => 'provisioner', 'password' => 'central-admin-fixture', 'adminDatabase' => 'postgres'];
        $data['verified'] = app(CentralDatabase::class)->fingerprint($data);
        Setting::saveCurrent([...Setting::current(), 'centralDatabase' => $data]);

        return $data;
    }

    public function test_catalog_credentials_are_unique_encrypted_and_never_returned_to_the_browser(): void
    {
        $owner = $this->actor();
        $first = $this->stack($owner);
        $second = $this->stack($owner);
        $values = $first->provider_data['environment'];
        $this->assertNotSame($values['DB_PASSWORD'], $second->provider_data['environment']['DB_PASSWORD']);
        $this->assertNotSame($values['DB_PASSWORD'], $values['DATABASE_ROOT_PASSWORD']);
        $this->assertNotSame($values['DB_PASSWORD'], $values['REDIS_PASSWORD']);
        $this->assertStringNotContainsString($values['DB_PASSWORD'], DB::table('applications')->where('id', $first->id)->value('provider_data'));
        $response = $this->actingAs($owner)->getJson('/api/stacks/'.$first->id)->assertOk()->assertJsonPath('database.host', 'database');
        $this->assertStringNotContainsString($values['DB_PASSWORD'], $response->getContent());
        $this->putJson('/api/stacks/'.$first->id.'/environment', ['variables' => [['key' => 'DB_PASSWORD', 'value' => 'replacement']]])->assertUnprocessable();
        $this->assertSame($values, $first->fresh()->provider_data['environment']);
    }

    public function test_stack_only_manager_can_edit_own_limits_but_not_other_stacks_or_platform_settings(): void
    {
        $owner = $this->actor();
        $other = $this->actor();
        $app = $this->stack($owner);
        $foreign = $this->stack($other);
        $limits = ['memoryMiB' => 2048, 'cpus' => 2, 'pids' => 512];
        $this->actingAs($owner)->putJson('/api/stacks/'.$app->id.'/resources', $limits)->assertOk();
        $this->putJson('/api/stacks/'.$foreign->id.'/resources', $limits)->assertNotFound();
        $this->putJson('/api/stack-resources/settings', $limits)->assertForbidden();
        $this->getJson('/api/central-database/settings')->assertForbidden();
        $this->assertFalse(ManagedServer::find($app->server_id)->visibleTo($owner));
        $this->putJson('/api/stacks/'.$app->id.'/resources', [...$limits, 'cpus' => 32])->assertUnprocessable();
        Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $owner->id, 'state' => 'submitted', 'action' => 'deploy']);
        $this->putJson('/api/stacks/'.$app->id.'/resources', $limits)->assertConflict();
    }

    public function test_central_configuration_requires_a_test_and_hides_admin_credentials(): void
    {
        $admin = $this->actor('admin');
        $values = $this->central();
        $this->actingAs($admin)->getJson('/api/central-database/settings')->assertOk()->assertJsonPath('hasPassword', true)->assertJsonPath('tested', true)->assertJsonMissingPath('password');
        $this->assertStringNotContainsString($values['password'], $this->getJson('/api/settings')->assertOk()->getContent());
        $this->postJson('/api/central-database/settings', [...$values, 'host' => 'changed.example.test'])->assertUnprocessable();
        $this->postJson('/api/central-database/settings', [...$values, 'enabled' => false, 'password' => ''])->assertOk();
        $this->assertSame($values['password'], app(CentralDatabase::class)->settings()['password']);
        $reordered = array_reverse($values, true);
        $this->assertSame(app(CentralDatabase::class)->fingerprint($values), app(CentralDatabase::class)->fingerprint($reordered));
    }

    public function test_central_connection_is_tested_read_only_before_activation(): void
    {
        $settings = $this->central();
        $settings['enabled'] = false;
        unset($settings['verified']);
        Setting::saveCurrent([...Setting::current(), 'centralDatabase' => $settings]);
        $pdo = new StackDatabaseFixture;
        $this->mock(CentralDatabaseConnection::class)->shouldReceive('connect')->once()->andReturn($pdo);
        $this->actingAs($this->actor('admin'))->postJson('/api/central-database/test')->assertOk();
        $this->assertSame(['SELECT 1'], $pdo->queries);
        $this->assertSame([], $pdo->statements);
        $this->getJson('/api/central-database/settings')->assertJsonPath('tested', true)->assertJsonPath('enabled', false);
        $this->postJson('/api/central-database/settings', [...$settings, 'enabled' => true, 'password' => ''])->assertOk();
        $this->assertTrue(app(CentralDatabase::class)->active()['enabled']);
    }

    public function test_central_mysql_creates_only_a_stack_database_account_once_and_retains_credentials(): void
    {
        $this->central();
        $app = $this->stack($this->actor(), 'laravel', 'central');
        $environment = $app->provider_data['environment'];
        $pdo = new StackDatabaseFixture;
        $this->mock(CentralDatabaseConnection::class)->shouldReceive('connect')->once()->andReturn($pdo);
        app(CentralDatabase::class)->provision($app);
        app(CentralDatabase::class)->provision($app->fresh());
        $this->assertCount(3, $pdo->statements);
        $this->assertStringContainsString('REQUIRE SSL', $pdo->statements[1]);
        $this->assertSame('GRANT ALL PRIVILEGES ON `'.$environment['DB_DATABASE']."`.* TO '".$environment['DB_USERNAME']."'@'%'", $pdo->statements[2]);
        $this->assertSame($environment, $app->fresh()->provider_data['environment']);
        $this->assertSame('ready', $app->fresh()->provider_data['centralDatabase']['state']);
        $this->assertStringNotContainsString('central-admin-fixture', json_encode($environment));
    }

    public function test_central_postgres_role_has_no_cluster_management_privileges(): void
    {
        $this->central('pgsql');
        $app = $this->stack($this->actor(), 'python', 'central');
        $pdo = new StackDatabaseFixture;
        $this->mock(CentralDatabaseConnection::class)->shouldReceive('connect')->once()->andReturn($pdo);
        app(CentralDatabase::class)->provision($app);
        $this->assertStringContainsString('NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION', $pdo->statements[0]);
        $this->assertStringStartsWith('REVOKE ALL ON DATABASE', $pdo->statements[2]);
        $this->assertStringContainsString('?sslmode=verify-full&sslrootcert=', $app->provider_data['environment']['DATABASE_URL']);
    }

    public function test_uncertain_database_creation_is_never_retried_automatically(): void
    {
        $this->central();
        $app = $this->stack($this->actor(), 'laravel', 'central');
        $pdo = new StackDatabaseFixture;
        $pdo->fail = true;
        $this->mock(CentralDatabaseConnection::class)->shouldReceive('connect')->once()->andReturn($pdo);
        try {
            app(CentralDatabase::class)->provision($app);
            $this->fail('Expected SQL failure');
        } catch (HttpException $error) {
            $this->assertSame(502, $error->getStatusCode());
            $this->assertStringNotContainsString('SQL-secret', $error->getMessage());
        }
        $this->assertSame('failed', $app->fresh()->provider_data['centralDatabase']['state']);
        try {
            app(CentralDatabase::class)->provision($app->fresh());
            $this->fail('Expected fail closed');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertCount(1, $pdo->statements);
    }

    public function test_catalog_creation_freezes_the_database_choice_and_enforces_maximum_resources(): void
    {
        $owner = $this->actor('admin');
        $template = $this->stack($owner);
        $template->forceDelete();
        GitlabAccount::create(['user_id' => $owner->id, 'base' => 'https://gitlab.example.test', 'token' => 'fixture', 'username' => 'owner']);
        Http::fake(['*/api/v4/projects/42' => Http::response(['id' => 42, 'ssh_url_to_repo' => 'git@gitlab.example.test:team/demo.git']), '*/repository/commits/main' => Http::response(['id' => str_repeat('e', 40)])]);
        $request = ['serverId' => $template->server_id, 'ownerId' => $owner->id, 'name' => 'my-portal', 'project' => 42, 'branch' => 'main',
            'buildPack' => 'dockerfile', 'path' => '/docker-compose.yml', 'catalog' => 'laravel', 'databaseMode' => 'stack',
            'port' => 20080, 'containerPort' => 8080, 'resources' => ['memoryMiB' => 1536, 'cpus' => 2, 'pids' => 384]];
        $response = $this->actingAs($owner)->postJson('/api/stacks', $request);
        $this->assertSame(201, $response->status(), $response->getContent());
        $app = Application::findOrFail($response->json('id'));
        $this->assertSame('dockercompose', $app->provider_data['buildPack']);
        $this->assertSame('stack', $app->provider_data['databaseMode']);
        $this->assertArrayHasKey('DB_PASSWORD', $app->provider_data['environment']);
        $this->postJson('/api/stacks', [...$request, 'name' => 'too-big', 'port' => 20081, 'resources' => ['memoryMiB' => 99999, 'cpus' => 2, 'pids' => 384]])->assertUnprocessable();
        $this->postJson('/api/stacks', [...$request, 'name' => 'central', 'port' => 20082, 'databaseMode' => 'central'])->assertUnprocessable();
    }

    public function test_changed_central_settings_block_pending_creation_before_any_sql_is_sent(): void
    {
        $settings = $this->central();
        $app = $this->stack($this->actor(), 'laravel', 'central');
        Setting::saveCurrent([...Setting::current(), 'centralDatabase' => [...$settings, 'host' => 'different.example.test']]);
        $this->mock(CentralDatabaseConnection::class)->shouldNotReceive('connect');
        try {
            app(CentralDatabase::class)->provision($app);
            $this->fail('Expected changed settings rejection');
        } catch (HttpException $error) {
            $this->assertContains($error->getStatusCode(), [409, 422]);
        }
        $this->assertSame('pending', $app->fresh()->provider_data['centralDatabase']['state']);
    }

    public function test_real_compose_validator_enforces_total_limits_and_the_catalog_recipe(): void
    {
        $app = $this->stack($this->actor());
        $document = app(StackCatalog::class)->compose('laravel', 'stack');
        $policy = ['budget' => $app->provider_data['resources'], 'environment' => app(StackResources::class)->environment($app), 'expected' => $document];
        $validate = function (array $document, array $policy): bool {
            $process = new Process([getenv('OLYMPRA_TEST_PYTHON') ?: 'python', resource_path('provisioning/validate-stack.py'), '20080', json_encode($policy)], null,
                PHP_OS_FAMILY === 'Windows' ? ['PYTHONPATH' => base_path('../.tools/ansible-validation')] : []);
            $process->setInput(json_encode($document))->setTimeout(15)->run();

            return $process->isSuccessful() && (json_decode($process->getOutput(), true)['ok'] ?? false);
        };
        $this->assertTrue($validate($document, $policy));
        $tampered = $document;
        $tampered['services']['database']['ports'] = ['20080:3306'];
        $this->assertFalse($validate($tampered, $policy));
        unset($policy['expected']);
        foreach ([['cpus' => 'NaN'], ['pids_limit' => -1], ['mem_limit' => '0m'], ['memswap_limit' => '0m'], ['cpus' => 32]] as $invalid) {
            $tampered = $document;
            $tampered['services']['app'] = [...$tampered['services']['app'], ...$invalid];
            $this->assertFalse($validate($tampered, $policy));
        }
        unset($document['services']['app']['pids_limit']);
        $this->assertFalse($validate($document, $policy));
    }
}

class StackDatabaseFixture extends \PDO
{
    public array $statements = [];

    public array $queries = [];

    public bool $fail = false;

    public function __construct() {}

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $this->queries[] = $query;

        return new StackDatabaseStatementFixture;
    }

    public function quote(string $string, int $type = \PDO::PARAM_STR): string|false
    {
        return "'".$string."'";
    }

    public function exec(string $statement): int|false
    {
        $this->statements[] = $statement;
        if ($this->fail) {
            throw new \RuntimeException('SQL-secret');
        }

        return 0;
    }
}

class StackDatabaseStatementFixture extends \PDOStatement
{
    public function __construct() {}

    public function fetchColumn(int $column = 0): mixed
    {
        return 1;
    }
}
