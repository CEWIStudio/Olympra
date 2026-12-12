<?php

namespace Tests\Feature;

use App\Models\KumaMonitor;
use App\Models\LocalGroup;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\KumaMonitoring;
use App\Services\KumaSocket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class KumaMonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Setting::saveCurrent([...Setting::current(), 'kuma' => ['enabled' => true, 'autoRegister' => true, 'controlToken' => 'KUMA-JWT-FIXTURE']]);
    }

    private function user(string $role = 'viewer', array $groups = []): User
    {
        return User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'groups' => $groups, 'local_login_enabled' => true, 'managed_locally' => true]);
    }

    private function protocol(array &$catalog, array &$adds, array $statuses = [], array $liveStatuses = []): void
    {
        $pending = '';
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$catalog, &$adds, &$pending, $statuses, $liveStatuses) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertStringStartsWith('http://uptime-kuma:3001/socket.io/', $request->url());
            if ($request->method() === 'GET' && empty($query['sid'])) {
                return Http::response('0'.json_encode(['sid' => 'fixture_session']));
            }
            if ($request->method() === 'POST') {
                $body = $request->body();
                if (preg_match('/^42([0-9]+)(\[.*)$/s', $body, $match)) {
                    $event = json_decode($match[2], true);
                    $result = ['ok' => true];
                    $events = [];
                    if (in_array($event[0], ['loginByToken', 'login'], true)) {
                        if ($event[0] === 'login') {
                            $result['token'] = 'NEW-JWT-FIXTURE';
                        }
                        $events[] = '42'.json_encode(['monitorList', $catalog]);
                        foreach ($catalog as $id => $monitor) {
                            $events[] = '42'.json_encode(['heartbeatList', $id, [
                                ['time' => now()->subMinutes(10)->toDateTimeString(), 'status' => 1, 'ping' => 10],
                                ['time' => now()->subMinute()->toDateTimeString(), 'status' => $statuses[$id] ?? 1, 'ping' => 12, 'msg' => 'PRIVATE-HEARTBEAT-MESSAGE'],
                            ]]);
                            $events[] = '42'.json_encode(['uptime', $id, 24, 0.995]);
                            if (isset($liveStatuses[$id])) {
                                $events[] = '42'.json_encode(['heartbeat', $id, ['time' => now()->toDateTimeString(), 'status' => $liveStatuses[$id]]]);
                            }
                        }
                    } elseif ($event[0] === 'add') {
                        $adds[] = $event[1];
                        $id = 100 + count($adds);
                        $catalog[$id] = ['id' => $id, ...$event[1]];
                        $result['monitorID'] = $id;
                    }
                    $events[] = '43'.$match[1].json_encode([$result]);
                    $pending = implode("\x1e", $events);
                }

                return Http::response('ok');
            }
            if ($pending !== '') {
                $result = $pending;
                $pending = '';

                return Http::response($result);
            }

            return Http::response('40'.json_encode(['sid' => 'namespace']));
        });
    }

    private function catalog(): array
    {
        return [1 => ['id' => 1, 'name' => 'VM SSH', 'type' => 'port', 'active' => true, 'interval' => 60, 'url' => 'https://secret:password@example.test/?token=PRIVATE-URL', 'hostname' => '192.0.2.50', 'port' => 22],
            2 => ['id' => 2, 'name' => 'Private service', 'type' => 'http', 'active' => true, 'interval' => 60],
            3 => ['id' => 3, 'name' => 'Paused service', 'type' => 'http', 'active' => false, 'interval' => 60]];
    }

    public function test_visible_names_show_the_hub_label_and_hide_the_internal_registration_suffix(): void
    {
        \App\Models\Setting::saveCurrent([...\App\Models\Setting::current(), 'name' => 'DSEHub']);
        $raw = 'Olympra · test-vm [olympra:01a1e9e3-9192-74cc-8700-e5da57b1d455]';
        $vm = ManagedServer::create(['name' => 'test-vm', 'host' => '192.0.2.50', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        $hub = ManagedServer::create(['name' => 'Olympra-hub', 'host' => 'host.docker.internal', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        $monitor = KumaMonitor::create(['id' => 99, 'name' => $raw, 'type' => 'port', 'server_id' => $vm->id]);
        KumaMonitor::create(['id' => 100, 'name' => $raw, 'type' => 'port', 'server_id' => $hub->id]);
        $this->assertSame('test-vm', $monitor->displayName());
        $this->assertSame($raw, $monitor->fresh()->name);
        $monitor->name = 'Database [production]';
        $this->assertSame('Database [production]', $monitor->displayName());
        $admin = $this->user('admin');
        $settings = $this->actingAs($admin)->getJson('/api/monitoring/settings')->assertOk()->json('monitors');
        $dashboard = app(KumaMonitoring::class)->dashboard($admin)['monitors'];
        foreach ([$settings, $dashboard] as $rows) {
            $rows = collect($rows)->keyBy('id');
            $this->assertSame('test-vm', $rows[99]['name']);
            $this->assertSame($vm->id, $rows[99]['serverId']);
            $this->assertSame('DSEHub-hub', $rows[100]['name']);
            $this->assertSame($hub->id, $rows[100]['serverId']);
        }
    }

    public function test_real_polling_protocol_collects_status_uptime_and_history_without_secret_fields(): void
    {
        $catalog = $this->catalog();
        $adds = [];
        $this->protocol($catalog, $adds, [2 => 0]);
        app(KumaMonitoring::class)->poll();
        $admin = $this->user('admin');
        $result = app(KumaMonitoring::class)->dashboard($admin);
        $this->assertTrue($result['healthy']);
        $this->assertSame(1, $result['counts']['up']);
        $this->assertSame(1, $result['counts']['down']);
        $this->assertSame(1, $result['counts']['paused']);
        $this->assertSame(0.995, $result['monitors'][0]['uptime24h']);
        $this->assertDatabaseCount('kuma_samples', 6);
        $this->assertStringNotContainsString('PRIVATE-URL', json_encode($result));
        $this->assertStringNotContainsString('PRIVATE-HEARTBEAT-MESSAGE', json_encode($result));
        $this->actingAs($admin)->getJson('/api/monitoring?summary=1')->assertOk()
            ->assertJsonPath('counts.down', 1)->assertJsonCount(1, 'monitors')
            ->assertJsonMissingPath('monitors.0.history')->assertDontSee('PRIVATE-URL');
        app(KumaMonitoring::class)->poll();
        $this->assertDatabaseCount('kuma_samples', 6);
    }

    public function test_manual_collection_uses_the_newer_offline_heartbeat_over_online_history(): void
    {
        $catalog = $this->catalog();
        $adds = [];
        $this->protocol($catalog, $adds, liveStatuses: [1 => 0]);

        $result = $this->actingAs($this->user('admin'))->postJson('/api/monitoring/collect')->assertOk()->json();
        $monitor = collect($result['monitors'])->firstWhere('id', 1);
        $this->assertSame('down', $monitor['state']);
        $this->assertSame(now()->toIso8601String(), $monitor['checkedAt']);
        $this->assertNull($monitor['ping']);
    }

    public function test_kuma_login_ack_without_monitor_list_keeps_the_last_catalogue(): void
    {
        $monitor = KumaMonitor::create(['id' => 9, 'name' => 'Existing', 'type' => 'port', 'present' => true]);
        $reads = 0;
        Http::fake(function ($request) use (&$reads) {
            if ($request->method() === 'POST') {
                return Http::response('ok');
            }

            return match (++$reads) {
                1 => Http::response('0{"sid":"fixture"}'),
                2 => Http::response('40'),
                3 => Http::response('431[{"ok":true}]'),
                default => Http::response('not available', 503),
            };
        });
        $service = app(KumaMonitoring::class);
        $service->poll();
        $this->assertSame(4, $reads);
        $this->assertTrue($monitor->fresh()->present);
        $this->assertFalse($service->dashboard($this->user('admin'))['healthy']);
    }

    public function test_existing_hub_gets_one_http_monitor_without_a_vm_provision(): void
    {
        $hub = ManagedServer::create(['name' => 'Olympra-hub', 'host' => 'host.docker.internal', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        $catalog = [];
        $adds = [];
        $this->protocol($catalog, $adds);
        $service = app(KumaMonitoring::class);
        $service->registerPending();
        $service->registerPending();

        $this->assertCount(1, $adds);
        $this->assertSame('http', $adds[0]['type']);
        $this->assertSame('http://app:8000/up', $adds[0]['url']);
        $this->assertSame('Olympra-hub', $adds[0]['name']);
        $this->assertStringContainsString('[olympra:'.$hub->id.']', $adds[0]['description']);
        $this->assertSame('registered', $hub->fresh()->kuma_registration_state);
        $this->assertSame($hub->id, KumaMonitor::findOrFail(101)->server_id);
        $this->assertDatabaseCount('vm_provisions', 0);

        $this->actingAs($this->user('admin'))->postJson('/api/monitoring/servers/'.$hub->id.'/register')->assertAccepted();
        $service->registerPending();
        $this->assertCount(1, $adds);
        $this->assertSame(101, (int) $hub->fresh()->kuma_monitor_id);
    }

    public function test_viewer_only_receives_assigned_servers_or_groups_and_counts_are_filtered(): void
    {
        $catalog = $this->catalog();
        $adds = [];
        $this->protocol($catalog, $adds);
        app(KumaMonitoring::class)->poll();
        $viewer = $this->user();
        $server = ManagedServer::create(['name' => 'VM', 'host' => '192.0.2.50', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [$viewer->subject]]);
        KumaMonitor::findOrFail(1)->update(['server_id' => $server->id]);
        $response = $this->actingAs($viewer)->getJson('/api/monitoring')->assertOk()->assertJsonCount(1, 'monitors')->assertJsonPath('counts.up', 1);
        $this->assertStringNotContainsString('Private service', $response->getContent());
        $this->getJson('/api/monitoring/settings')->assertForbidden();
        $this->postJson('/api/monitoring/collect')->assertForbidden();
        $this->actingAs($this->user('viewer', ['monitoring-team']));
        KumaMonitor::findOrFail(2)->update(['groups' => ['monitoring-team']]);
        $this->getJson('/api/monitoring')->assertOk()->assertJsonCount(1, 'monitors')->assertJsonPath('monitors.0.id', 2)->assertJsonPath('monitors.0.serverId', null);
    }

    public function test_stale_or_failed_collection_never_keeps_a_green_current_status(): void
    {
        $catalog = $this->catalog();
        $adds = [];
        $this->protocol($catalog, $adds);
        app(KumaMonitoring::class)->poll();
        $this->travel(4)->minutes();
        $result = app(KumaMonitoring::class)->dashboard($this->user('admin'));
        $this->assertFalse($result['healthy']);
        $this->assertSame(3, $result['counts']['unknown']);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('unavailable', 503)]);
        app(KumaMonitoring::class)->poll();
        $result = app(KumaMonitoring::class)->dashboard($this->user('admin'));
        $this->assertSame(0, $result['counts']['up']);
        $this->assertNotEmpty($result['monitors'][0]['history']);
    }

    public function test_login_keeps_only_encrypted_token_and_requires_admin_and_https(): void
    {
        $catalog = $this->catalog();
        $adds = [];
        $this->protocol($catalog, $adds);
        $this->actingAs($this->user())->postJson('https://localhost/api/monitoring/connect', ['username' => 'admin', 'password' => 'KUMA-PASSWORD'])->assertForbidden();
        $this->actingAs($this->user('admin'))->postJson('http://localhost/api/monitoring/connect', ['username' => 'admin', 'password' => 'KUMA-PASSWORD'])->assertUnprocessable();
        $this->postJson('https://localhost/api/monitoring/connect', ['username' => 'admin', 'password' => 'KUMA-PASSWORD'])->assertOk();
        $this->assertSame('NEW-JWT-FIXTURE', Setting::current()['kuma']['controlToken']);
        $this->assertStringNotContainsString('NEW-JWT-FIXTURE', DB::table('settings')->value('value'));
        $this->assertArrayNotHasKey('password', Setting::current()['kuma']);
        $this->assertStringNotContainsString('NEW-JWT-FIXTURE', $this->getJson('/api/monitoring/settings')->assertOk()->getContent());
        $this->assertStringNotContainsString('NEW-JWT-FIXTURE', $this->getJson('/api/settings')->assertOk()->getContent());
    }

    public function test_new_vm_registration_is_idempotent_and_does_not_require_a_new_vm(): void
    {
        $admin = $this->user('admin');
        $server = ManagedServer::create(['name' => 'Test VM', 'host' => '192.0.2.80', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        VmProvision::create(['server_id' => $server->id, 'user_id' => $admin->id, 'vmid' => 101, 'cluster_key' => str_repeat('a', 64), 'state' => 'succeeded', 'stage' => 'ready', 'plan' => ['name' => 'Test VM']]);
        $catalog = [];
        $adds = [];
        $this->protocol($catalog, $adds);
        app(KumaMonitoring::class)->queueRegistration($server);
        $this->assertSame('queued', $server->fresh()->kuma_registration_state);
        app(KumaMonitoring::class)->registerPending();
        $this->assertSame('registered', $server->fresh()->kuma_registration_state);
        $this->assertCount(1, $adds);
        $this->assertSame('port', $adds[0]['type']);
        $this->assertSame(22, $adds[0]['port']);
        $this->assertSame('192.0.2.80', $adds[0]['hostname']);
        $server->update(['kuma_registration_state' => 'queued']);
        app(KumaMonitoring::class)->registerPending();
        $this->assertCount(1, $adds);
        $this->assertSame($server->id, KumaMonitor::findOrFail($server->fresh()->kuma_monitor_id)->server_id);
    }

    public function test_deleted_group_cannot_regrant_old_monitor_visibility_when_recreated(): void
    {
        $admin = $this->user('admin');
        $group = LocalGroup::create(['name' => 'monitor-team', 'description' => '']);
        KumaMonitor::create(['id' => 1, 'name' => 'Service', 'type' => 'http', 'groups' => ['monitor-team']]);
        $this->actingAs($admin)->deleteJson('/api/groups/'.$group->id)->assertOk();
        $this->assertSame([], KumaMonitor::findOrFail(1)->groups);
    }

    public function test_real_engine_io_transport_when_protocol_fixture_is_available(): void
    {
        $origin = getenv('KUMA_PROTOCOL_TEST_URL');
        if (! $origin) {
            $this->markTestSkipped('Local Socket.IO protocol fixture not requested.');
        }
        config(['olympra.kuma_internal_url' => $origin]);
        $socket = new KumaSocket;
        try {
            $socket->authenticate('protocol-fixture-token');
            $this->assertSame('Protocol SSH', $socket->monitors[1]['name']);
            $this->assertCount(1, $socket->heartbeats[1]);
            $this->assertSame(0.999, $socket->uptime[1]);
            $result = $socket->call('add', [['name' => 'Protocol new monitor', 'type' => 'port', 'port' => 22]]);
            $this->assertTrue($result['ok']);
            $this->assertSame(31, $result['monitorID']);
        } finally {
            $socket->close();
        }
    }
}
