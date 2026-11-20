<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Proxmox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProxmoxConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::saveCurrent([...Setting::current(), 'proxmox' => ['url' => 'https://pve.example.test:8006', 'tokenId' => 'olympra@pve!Hub', 'tokenSecret' => 'private-test-secret']]);
        $this->actingAs(User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin']));
    }

    public function test_connection_errors_are_actionable_without_exposing_exception_or_credentials(): void
    {
        foreach ([['cURL error 60: certificate issuer private-test-secret', 502, 'TLS-certificaatcontrole'], ['cURL error 28: operation timed out', 504, '25 seconden'], ['cURL error 6: could not resolve host', 502, 'DNS'], ['cURL error 7: connection refused', 502, 'poort 8006']] as [$detail, $status, $expected]) {
            Http::swap(new Factory);
            Http::fake(fn () => throw new ConnectionException($detail));
            $this->postJson('/api/proxmox/test')->assertStatus($status)->assertSee($expected)->assertDontSee('private-test-secret')->assertDontSee('cURL error');
        }
    }

    public function test_api_token_and_privilege_failures_are_distinguished_from_tls_errors(): void
    {
        foreach ([401, 403] as $status) {
            Http::swap(new Factory);
            Http::fake(['*' => Http::response(['errors' => 'private-upstream-detail'], $status)]);
            $this->postJson('/api/proxmox/test')->assertStatus(502)->assertSee('HTTP '.$status)->assertDontSee('private-upstream-detail');
        }
    }

    public function test_connection_test_uses_saved_token_and_keeps_tls_verification_enabled(): void
    {
        $verify = null;
        Http::fake(function ($request, $options) use (&$verify) {
            $verify = $options['verify'] ?? true;

            return Http::response(['data' => [['type' => 'node', 'node' => 'pve']]]);
        });
        for ($i = 0; $i < 16; $i++) {
            $this->getJson('/api/me')->assertOk();
        }
        $this->postJson('/api/proxmox/test')->assertOk()->assertJsonPath('resources.0.node', 'pve');
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'PVEAPIToken=olympra@pve!Hub=private-test-secret') && $request->url() === 'https://pve.example.test:8006/api2/json/cluster/resources');
        $this->assertTrue($verify);
    }

    public function test_invalid_success_response_is_reported_without_a_server_error(): void
    {
        Http::fake(['*' => Http::response('<html>wrong proxy</html>', 200)]);
        $this->postJson('/api/proxmox/test')->assertStatus(502)->assertSee('geen geldige resourcelijst');
    }

    public function test_parameterless_post_uses_a_json_object_for_proxmox(): void
    {
        Http::fake(['*' => Http::response(['data' => 'UPID:test'])]);
        $api = new Proxmox(Setting::current()['proxmox']);
        $api->request('POST', '/nodes/pve/qemu/101/status/start');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->body() === '{}');
    }
}
