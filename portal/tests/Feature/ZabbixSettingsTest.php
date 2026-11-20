<?php

namespace Tests\Feature;

use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Services\PlaybookSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ZabbixSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): array
    {
        $settings = PlaybookSource::defaults();
        $settings['token'] = 'private-ansible-token';
        $settings['defaults']['zabbix'] = [...$settings['defaults']['zabbix'], 'enabled' => true, 'server' => 'old.example.test', 'activeServer' => 'old.example.test', 'psk' => str_repeat('a', 64)];
        Setting::saveCurrent([...Setting::current(), 'ansible' => $settings]);
        $this->actingAs(User::factory()->create(['subject' => 'local:admin', 'role' => 'admin']));

        return $settings;
    }

    public function test_existing_zabbix_settings_are_retained_and_all_responses_redact_psk(): void
    {
        $this->admin();
        $this->getJson('/api/zabbix/settings')->assertOk()->assertJsonPath('server', 'old.example.test')->assertJsonPath('hasPsk', true)->assertJsonPath('psk', '');
        $this->postJson('/api/zabbix/settings', ['enabled' => true, 'server' => 'new.example.test', 'activeServer' => 'proxy.example.test', 'psk' => ''])->assertOk();
        $this->assertSame(str_repeat('a', 64), app(PlaybookSource::class)->settings()['defaults']['zabbix']['psk']);
        $this->getJson('/api/ansible/settings')->assertJsonPath('defaults.zabbix.server', 'new.example.test');
        foreach (['/api/settings', '/api/zabbix/settings', '/api/ansible/settings'] as $url) {
            $response = $this->getJson($url)->assertOk();
            $this->assertStringNotContainsString(str_repeat('a', 64), $response->getContent());
            $this->assertStringNotContainsString('private-ansible-token', $response->getContent());
        }
        $this->assertStringNotContainsString(str_repeat('a', 64), DB::table('settings')->where('id', 1)->value('value'));
    }

    public function test_ansible_package_save_does_not_override_central_zabbix_even_from_older_clients(): void
    {
        $legacy = $this->admin();
        $this->postJson('/api/zabbix/settings', ['enabled' => true, 'server' => 'central.example.test', 'activeServer' => 'central.example.test'])->assertOk();
        $data = $legacy;
        unset($data['defaults']['zabbix']);
        $data['token'] = '';
        $data['defaults']['packages'] = ['htop'];
        $this->postJson('/api/ansible/settings', $data)->assertOk();
        $this->assertSame(['htop'], app(PlaybookSource::class)->settings()['defaults']['packages']);
        $this->assertSame('central.example.test', app(PlaybookSource::class)->settings()['defaults']['zabbix']['server']);
        $this->postJson('/api/ansible/settings', $legacy)->assertOk();
        $this->assertSame('central.example.test', app(PlaybookSource::class)->settings()['defaults']['zabbix']['server']);
    }

    public function test_central_changes_do_not_overwrite_existing_vm_profiles_or_enqueue_tasks(): void
    {
        Queue::fake();
        $this->admin();
        $profile = PlaybookSource::defaults()['defaults'];
        $profile['zabbix']['server'] = 'vm-specific.example.test';
        $server = ManagedServer::create(['name' => 'Existing VM', 'host' => '192.0.2.50', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [], 'software_profile' => $profile]);
        $this->postJson('/api/zabbix/settings', ['enabled' => true, 'server' => 'central.example.test', 'activeServer' => 'central.example.test'])->assertOk();
        $this->assertSame($profile, $server->fresh()->software_profile);
        Queue::assertNothingPushed();
    }

    public function test_zabbix_configuration_is_admin_only_and_rejects_invalid_addresses_or_missing_servers(): void
    {
        $this->getJson('/api/zabbix/settings')->assertUnauthorized();
        $viewer = User::factory()->create(['subject' => 'local:viewer', 'role' => 'viewer']);
        $this->actingAs($viewer)->getJson('/api/zabbix/settings')->assertForbidden();
        $this->postJson('/api/zabbix/settings', ['enabled' => false])->assertForbidden();
        $this->actingAs(User::factory()->create(['subject' => 'local:admin', 'role' => 'admin']));
        $this->postJson('/api/zabbix/settings', ['enabled' => true])->assertUnprocessable();
        $this->postJson('/api/zabbix/settings', ['enabled' => true, 'server' => 'bad;command', 'activeServer' => 'valid.example.test'])->assertUnprocessable();
        $this->postJson('/api/zabbix/settings', ['enabled' => true, 'server' => 'valid.example.test', 'activeServer' => 'valid.example.test', 'psk' => 'invalid'])->assertUnprocessable();
    }
}
