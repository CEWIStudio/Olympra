<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProxmoxCertificateTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = storage_path('framework/testing/proxmox-ca-'.bin2hex(random_bytes(8)));
        config(['olympra.proxmox_ca_directory' => $this->directory.'/certificates']);
        Setting::saveCurrent([...Setting::current(), 'proxmox' => ['url' => 'https://pve.example.test:8006', 'tokenId' => 'admin@pve!Hub', 'tokenSecret' => 'private-test-secret']]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['subject' => 'local:breakglass', 'role' => 'admin']));
    }

    private function certificate(bool $isCa = true, int $days = 30): string
    {
        File::ensureDirectoryExists($this->directory);
        $config = $this->directory.'/openssl.cnf';
        $constraint = $isCa ? 'TRUE' : 'FALSE';
        File::put($config, "[req]\ndistinguished_name=dn\nx509_extensions=v3_ca\nprompt=no\n[dn]\nCN=Olympra Test CA\n[v3_ca]\nbasicConstraints=critical,CA:$constraint\nkeyUsage=critical,keyCertSign,cRLSign\n");
        $options = ['config' => $config, 'private_key_bits' => 2048, 'x509_extensions' => 'v3_ca'];
        $key = openssl_pkey_new($options);
        $csr = openssl_csr_new(['commonName' => 'Olympra Test CA'], $key, $options);
        $cert = openssl_csr_sign($csr, null, $key, $days, $options);
        openssl_x509_export($cert, $pem);

        return $pem;
    }

    public function test_ca_import_requires_administrator_access(): void
    {
        $this->postJson('/api/proxmox/ca')->assertUnauthorized();
        $this->withoutMiddleware(RefreshIdentity::class)->actingAs(User::factory()->create(['role' => 'operator', 'subject' => 'authentik:operator']));
        $this->postJson('/api/proxmox/ca')->assertForbidden();
        $this->deleteJson('/api/proxmox/ca')->assertForbidden();
    }

    public function test_ca_is_persistent_used_for_tls_and_retained_on_settings_save(): void
    {
        $this->admin();
        $this->post('/api/proxmox/ca', ['certificate' => UploadedFile::fake()->createWithContent('ca.pem', $this->certificate())], ['Accept' => 'application/json'])->assertOk();
        $settings = Setting::current();
        $path = config('olympra.proxmox_ca_directory').DIRECTORY_SEPARATOR.$settings['proxmox']['caFile'];
        $this->assertFileExists($path);
        $this->getJson('/api/settings')->assertJsonPath('proxmox.hasCa', true)->assertDontSee('caFile');
        $verify = null;
        Http::fake(function ($request, $options) use (&$verify) {
            $verify = $options['verify'];

            return Http::response(['data' => []]);
        });
        $this->postJson('/api/proxmox/test')->assertOk();
        $this->assertSame($path, $verify);
        $this->postJson('/api/settings', $settings)->assertOk();
        $this->assertSame($settings['proxmox']['caFile'], Setting::current()['proxmox']['caFile']);
        $this->deleteJson('/api/proxmox/ca')->assertOk();
        $this->getJson('/api/settings')->assertJsonPath('proxmox.hasCa', false);
    }

    public function test_invalid_or_private_material_cannot_be_imported_as_a_ca(): void
    {
        $this->admin();
        foreach ([$this->certificate(false), $this->certificate(true, 0), 'not a certificate', "-----BEGIN PRIVATE KEY-----\nsecret\n-----END PRIVATE KEY-----", str_repeat('x', 65537)] as $pem) {
            $this->post('/api/proxmox/ca', ['certificate' => UploadedFile::fake()->createWithContent('ca.pem', $pem)], ['Accept' => 'application/json'])->assertUnprocessable();
        }
        $this->assertArrayNotHasKey('caFile', Setting::current()['proxmox']);
    }

    public function test_changing_proxmox_origin_clears_the_previous_ca(): void
    {
        $this->admin();
        $this->post('/api/proxmox/ca', ['certificate' => UploadedFile::fake()->createWithContent('ca.pem', $this->certificate())], ['Accept' => 'application/json'])->assertOk();
        $settings = Setting::current();
        $settings['proxmox']['url'] = 'https://other.example.test:8006';
        $this->postJson('/api/settings', $settings)->assertOk();
        $this->assertArrayNotHasKey('caFile', Setting::current()['proxmox']);
    }
}
