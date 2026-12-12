<?php

namespace Tests\Feature;

use App\Jobs\RegisterZabbixHost;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\PlaybookSource;
use App\Services\VmManagementTarget;
use App\Services\ZabbixRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ZabbixRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private string $version = '7.0.20';

    private array $hosts = [];

    private array $creates = [];

    private bool $loseResponse = false;

    private bool $disableDuringLookup = false;

    private ?string $errorMethod = null;

    private mixed $verify = null;

    private string $directory;

    private const TOKEN = 'private-zabbix-api-token';

    private const PSK = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->actingAs(User::factory()->create(['subject' => 'local:admin', 'role' => 'admin']));
        $this->directory = storage_path('framework/testing/zabbix-ca-'.bin2hex(random_bytes(8)));
        config(['olympra.zabbix_ca_directory' => $this->directory.'/ca']);
        Http::preventStrayRequests();
        Http::fake(function ($request, $options) {
            $this->verify = $options['verify'] ?? null;
            $method = $request['method'];
            if ($method === $this->errorMethod) {
                return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['data' => self::TOKEN.' '.self::PSK]]);
            }
            $result = match ($method) {
                'apiinfo.version' => $this->version,
                'hostgroup.get' => [['groupid' => '10', 'name' => 'Linux servers']],
                'template.get' => [['templateid' => '20', 'name' => 'Linux by Zabbix agent active']],
                'proxy.get' => [['proxyid' => '30', version_compare($this->version, '7.0.0', '>=') ? 'name' : 'host' => 'Proxy']],
                'host.get' => $this->lookup(),
                'host.create' => $this->createHost($request['params']),
                'host.delete' => ['hostids' => $request['params']],
                default => throw new \RuntimeException('Unexpected API method')
            };

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function lookup(): array
    {
        if ($this->disableDuringLookup) {
            $stored = Setting::current();
            $stored['zabbixRegistration']['enabled'] = false;
            Setting::saveCurrent($stored);
        }

        return $this->hosts;
    }

    private function createHost(array $body): array
    {
        $this->creates[] = $body;
        $this->hosts = [['hostid' => '1001', 'host' => $body['host'], 'tags' => $body['tags'], 'interfaces' => $body['interfaces']]];
        if ($this->loseResponse) {
            $this->loseResponse = false;
            throw new ConnectionException('Lost response '.self::TOKEN);
        }

        return ['hostids' => ['1001']];
    }

    private function apiData(bool $enabled = false, ?string $proxy = null): array
    {
        return ['enabled' => $enabled, 'url' => 'https://zabbix.example.test/api_jsonrpc.php', 'token' => null, 'groupIds' => $enabled ? ['10'] : [], 'templateIds' => $enabled ? ['20'] : [], 'proxyId' => $proxy];
    }

    private function enable(?string $proxy = null): void
    {
        $this->postJson('/api/zabbix/settings', ['enabled' => true, 'server' => 'zabbix.example.test', 'activeServer' => 'zabbix.example.test', 'psk' => self::PSK, 'registration' => [...$this->apiData(), 'token' => self::TOKEN]])->assertOk();
        $this->postJson('/api/zabbix/test')->assertOk()->assertJsonPath('groups.0.name', 'Linux servers');
        $this->postJson('/api/zabbix/settings', ['registration' => $this->apiData(true, $proxy)])->assertOk();
    }

    private function server(): ManagedServer
    {
        $profile = app(PlaybookSource::class)->settings()['defaults'];
        $profile['zabbix']['hostname'] = 'test-vm';
        $profile['zabbix']['enabled'] = true;
        $profile['zabbix']['psk'] = self::PSK;
        $server = ManagedServer::create(['name' => 'test-vm', 'host' => '192.0.2.50', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [], 'software_profile' => $profile]);
        VmProvision::create(['user_id' => auth()->id(), 'server_id' => $server->id, 'vmid' => 103, 'cluster_key' => str_repeat('a', 64), 'state' => 'succeeded', 'stage' => 'ready', 'plan' => ['name' => 'test-vm', 'node' => 'pve1']]);

        return $server;
    }

    public function test_registration_is_disabled_by_default_and_requires_tested_credentials_to_enable(): void
    {
        $this->assertFalse(app(ZabbixRegistration::class)->settings()['enabled']);
        $this->assertNull(app(ZabbixRegistration::class)->queue($this->server()));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        $this->postJson('/api/zabbix/settings', ['registration' => [...$this->apiData(true), 'token' => self::TOKEN]])->assertUnprocessable();
        $this->postJson('/api/zabbix/settings', ['registration' => [...$this->apiData(), 'url' => 'http://zabbix.example.test/api_jsonrpc.php', 'token' => self::TOKEN]])->assertUnprocessable();
    }

    public function test_prepared_import_registers_after_install_without_a_provision_record(): void
    {
        $this->enable();
        $server = ManagedServer::create([
            'name' => 'edge', 'host' => '192.0.2.50', 'port' => 22, 'ssh_user' => 'olympra-apps',
            'groups' => [], 'subjects' => [], 'ansible_ready' => true, 'external_vmid' => 101,
            'external_cluster' => str_repeat('a', 64), 'external_identity' => str_repeat('b', 64),
            'software_profile' => ['zabbix' => ['enabled' => true, 'hostname' => 'edge', 'psk' => self::PSK]],
        ]);
        ManagementRun::create(['server_id' => $server->id, 'user_id' => auth()->id(), 'action' => 'software', 'state' => 'succeeded', 'plan' => ['component' => 'zabbix']]);
        $this->mock(VmManagementTarget::class)->shouldReceive('inspect')->once()
            ->withArgs(fn (ManagedServer $vm, bool $verify): bool => $vm->is($server) && $verify)->andReturn([]);
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($server);
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('registered', $row->fresh()->state);
        $this->assertSame(2, $this->creates[0]['tls_accept']);
    }

    public function test_retirement_finds_a_renamed_zabbix_host_by_its_saved_id(): void
    {
        $this->enable();
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($this->server());
        (new RegisterZabbixHost($row->id))->handle($service);
        $row->refresh();
        $this->assertSame('1001', $row->host_id);
        $this->hosts[0]['host'] = 'renamed-host';
        $service->removeOwnedHost($row);
        Http::assertSent(fn ($request) => $request['method'] === 'host.get' && ($request['params']['hostids'] ?? null) === ['1001']);
        Http::assertSent(fn ($request) => $request['method'] === 'host.delete' && $request['params'] === ['1001']);
    }

    public function test_connection_test_is_read_only_and_secrets_are_not_returned_or_reused_for_a_new_url(): void
    {
        $this->enable();
        $this->assertCount(0, $this->creates);
        $this->assertTrue($this->verify);
        foreach (['/api/zabbix/settings', '/api/settings', '/api/ansible/settings'] as $url) {
            $response = $this->getJson($url)->assertOk();
            $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
            $this->assertStringNotContainsString(self::PSK, $response->getContent());
        }
        $this->postJson('/api/zabbix/settings', ['registration' => [...$this->apiData(), 'url' => 'https://other.example.test/api_jsonrpc.php']])->assertUnprocessable();
        Http::assertNotSent(fn ($request) => $request['method'] === 'host.create');
    }

    public function test_successful_registration_is_idempotent_and_uses_frozen_agent_tls_groups_and_proxy(): void
    {
        $this->enable('30');
        $server = $this->server();
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($server);
        $service->queue($server);
        Queue::assertPushed(RegisterZabbixHost::class, 1);
        (new RegisterZabbixHost($row->id))->handle($service);
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('registered', $row->fresh()->state);
        $this->assertCount(1, $this->creates);
        $body = $this->creates[0];
        $this->assertSame('test-vm', $body['host']);
        $this->assertSame('192.0.2.50', $body['interfaces'][0]['ip']);
        $this->assertSame('10050', $body['interfaces'][0]['port']);
        $this->assertSame([['groupid' => '10']], $body['groups']);
        $this->assertSame([['templateid' => '20']], $body['templates']);
        $this->assertSame(2, $body['tls_accept']);
        $this->assertSame(self::PSK, $body['tls_psk']);
        $this->assertSame('30', $body['proxyid']);
        $this->assertSame(1, $body['monitored_by']);
        $this->assertStringNotContainsString(self::PSK, DB::table('zabbix_host_registrations')->where('id', $row->id)->value('plan'));
        Http::assertSent(fn ($request) => $request['method'] === 'host.create' && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN) && ! isset($request['auth']));
    }

    public function test_existing_unmanaged_host_is_not_adopted_updated_or_deleted(): void
    {
        $this->enable();
        $this->hosts = [['hostid' => '1010', 'host' => 'test-vm', 'tags' => [], 'interfaces' => []]];
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($this->server());
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('failed', $row->fresh()->state);
        $this->assertCount(0, $this->creates);
        $this->assertStringContainsString('niet gewijzigd', $row->fresh()->result['error']);
        Http::assertNotSent(fn ($request) => in_array($request['method'], ['host.update', 'host.delete', 'host.create'], true));
    }

    public function test_lost_create_response_can_be_retried_without_a_second_host_write(): void
    {
        $this->enable();
        $server = $this->server();
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($server);
        $this->loseResponse = true;
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('failed', $row->fresh()->state);
        $this->assertCount(1, $this->creates);
        $service->queue($server, true);
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('registered', $row->fresh()->state);
        $this->assertCount(1, $this->creates);
        $this->assertFalse($row->fresh()->result['created']);
    }

    public function test_disable_cancels_pending_registration_without_an_api_call_or_host_deletion(): void
    {
        $this->enable();
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($this->server());
        $this->postJson('/api/zabbix/settings', ['registration' => $this->apiData(false)])->assertOk();
        $before = Http::recorded()->count();
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('cancelled', $row->fresh()->state);
        $this->assertSame($before, Http::recorded()->count());
        $this->assertCount(0, $this->creates);
    }

    public function test_disable_during_lookup_and_changed_vm_profile_block_the_final_write(): void
    {
        $this->enable();
        $server = $this->server();
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($server);
        $this->disableDuringLookup = true;
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('failed', $row->fresh()->state);
        $this->assertCount(0, $this->creates);
        $this->disableDuringLookup = false;
        $this->postJson('/api/zabbix/settings', ['registration' => $this->apiData(true)])->assertOk();
        $service->queue($server, true);
        $server->update(['host' => '192.0.2.60']);
        $before = Http::recorded()->count();
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame($before, Http::recorded()->count());
        $this->assertCount(0, $this->creates);
    }

    public function test_api_errors_never_expose_response_secrets_and_do_not_retry_host_writes(): void
    {
        $this->enable();
        $this->errorMethod = 'host.create';
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($this->server());
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('failed', $row->fresh()->state);
        $text = $this->getJson('/api/zabbix/settings')->assertOk()->getContent();
        $this->assertStringNotContainsString(self::TOKEN, $text);
        $this->assertStringNotContainsString(self::PSK, $text);
        $this->assertSame(1, Http::recorded(fn ($request) => $request['method'] === 'host.create')->count());
    }

    public function test_zabbix_60_uses_body_auth_and_old_proxy_property_over_verified_https(): void
    {
        $this->version = '6.0.45';
        $this->enable('30');
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($this->server());
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('registered', $row->fresh()->state);
        $this->assertSame('30', $this->creates[0]['proxy_hostid']);
        $this->assertArrayNotHasKey('proxyid', $this->creates[0]);
        Http::assertSent(fn ($request) => $request['method'] === 'host.create' && ($request['auth'] ?? '') === self::TOKEN && ! $request->hasHeader('Authorization'));
        $this->assertTrue($this->verify);
    }

    public function test_registration_actions_are_admin_only_and_bad_certificate_material_is_rejected(): void
    {
        $this->actingAs(User::factory()->create(['subject' => 'local:viewer', 'role' => 'viewer']));
        $this->postJson('/api/zabbix/test')->assertForbidden();
        $this->postJson('/api/zabbix/registrations/missing/retry')->assertForbidden();
        $this->post('/api/zabbix/ca')->assertForbidden();
        $this->actingAs(User::factory()->create(['subject' => 'local:otheradmin', 'role' => 'admin']));
        $this->post('/api/zabbix/ca', ['certificate' => UploadedFile::fake()->createWithContent('ca.pem', "-----BEGIN PRIVATE KEY-----\nprivate\n-----END PRIVATE KEY-----")], ['Accept' => 'application/json'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_api_redirects_and_oversized_responses_are_not_followed_or_exposed(): void
    {
        $this->enable();
        Http::swap(new Factory);
        $redirectOption = null;
        Http::fake(function ($request, $options) use (&$redirectOption) {
            $redirectOption = $options['allow_redirects'] ?? null;

            return $request['method'] === 'apiinfo.version' ? Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '8.0.0']) : Http::response('', 302, ['Location' => 'https://other.example.test/api_jsonrpc.php']);
        });
        $this->postJson('/api/zabbix/test')->assertStatus(502);
        $this->assertFalse($redirectOption);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'other.example.test'));
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(str_repeat('x', 2 * 1024 * 1024 + 1))]);
        $this->postJson('/api/zabbix/test')->assertStatus(502);
    }

    public function test_zabbix_80_sets_direct_server_monitoring_explicitly(): void
    {
        $this->version = '8.0.0';
        $this->enable();
        $service = app(ZabbixRegistration::class);
        $row = $service->queue($this->server());
        (new RegisterZabbixHost($row->id))->handle($service);
        $this->assertSame('registered', $row->fresh()->state);
        $this->assertSame(0, $this->creates[0]['monitored_by']);
        $this->assertArrayNotHasKey('proxyid', $this->creates[0]);
    }

    public function test_registration_history_is_preserved_when_rollback_would_drop_tracking(): void
    {
        $this->enable();
        $row = app(ZabbixRegistration::class)->queue($this->server());
        $migration = require database_path('migrations/2026_11_17_194318_create_zabbix_host_registrations_table.php');
        try {
            $migration->down();
            $this->fail('Tracking removed');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('registratiehistorie', $error->getMessage());
        }
        $this->assertDatabaseHas('zabbix_host_registrations', ['id' => $row->id, 'state' => 'queued']);
    }

    public function test_custom_ca_keeps_tls_validation_and_disables_registration_until_retested(): void
    {
        $this->enable();
        File::ensureDirectoryExists($this->directory);
        $file = $this->directory.'/openssl.cnf';
        File::put($file, "[req]\ndistinguished_name=dn\nx509_extensions=v3_ca\nprompt=no\n[dn]\nCN=Test Zabbix CA\n[v3_ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n");
        $options = ['config' => $file, 'private_key_bits' => 2048, 'x509_extensions' => 'v3_ca'];
        $key = openssl_pkey_new($options);
        $csr = openssl_csr_new(['commonName' => 'Test Zabbix CA'], $key, $options);
        $cert = openssl_csr_sign($csr, null, $key, 30, $options);
        openssl_x509_export($cert, $pem);
        $this->post('/api/zabbix/ca', ['certificate' => UploadedFile::fake()->createWithContent('ca.pem', $pem)], ['Accept' => 'application/json'])->assertOk();
        $config = app(ZabbixRegistration::class)->settings();
        $this->assertFalse($config['enabled']);
        $this->assertNull($config['verifiedKey']);
        $this->postJson('/api/zabbix/test')->assertOk();
        $this->assertSame(config('olympra.zabbix_ca_directory').'/'.$config['caFile'], $this->verify);
        $this->assertFileExists($this->verify);
        $this->deleteJson('/api/zabbix/ca')->assertOk();
        $this->assertArrayNotHasKey('caFile', Setting::current()['zabbixRegistration']);
    }
}
