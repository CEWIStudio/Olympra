<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = storage_path('framework/testing/branding-'.bin2hex(random_bytes(8)));
        config(['olympra.branding_directory' => $this->directory]);
        Setting::saveCurrent([...Setting::current(), 'gitlabUrl' => 'https://gitlab.example.test']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'subject' => 'local:breakglass', 'role' => 'admin', 'password' => 'long-test-password']);
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1cAAAAASUVORK5CYII=');
    }

    public function test_only_administrators_can_view_or_change_branding(): void
    {
        $this->getJson('/api/branding')->assertUnauthorized();
        $this->postJson('/api/branding', ['primaryColor' => '#112233'])->assertUnauthorized();
        foreach (['viewer', 'operator'] as $role) {
            $user = User::create(['name' => $role, 'email' => $role.'@example.test', 'subject' => 'authentik:'.$role, 'role' => $role, 'password' => 'long-test-password']);
            $this->withoutMiddleware(RefreshIdentity::class)->actingAs($user);
            $this->getJson('/api/branding')->assertForbidden();
            $this->postJson('/api/branding', ['primaryColor' => '#112233'])->assertForbidden();
        }
        $this->assertDirectoryDoesNotExist($this->directory);
    }

    public function test_default_login_offers_a_pausable_orbit_scene(): void
    {
        $this->get('/login')->assertOk()
            ->assertSee('/js/orbits.js?', false)
            ->assertSee('Achtergrond pauzeren');
    }

    public function test_uploaded_branding_is_persistent_public_and_used_on_login_and_tab(): void
    {
        $this->actingAs($this->admin());
        $response = $this->post('/api/branding', ['primaryColor' => '#234abc', 'accentColor' => '#aabbcc',
            'logo' => UploadedFile::fake()->createWithContent('company.png', $this->png()),
            'background' => UploadedFile::fake()->createWithContent('background.png', $this->png())], ['Accept' => 'application/json']);
        $response->assertOk()->assertJsonPath('primaryColor', '#234abc')->assertJsonPath('customBackground', true)->assertJsonPath('primaryText', '#ffffff');
        $logoUrl = $response->json('logoUrl');
        $backgroundUrl = $response->json('backgroundUrl');
        $this->assertSame($logoUrl, $response->json('faviconUrl'));
        $this->assertFileExists($this->directory.'/'.basename($logoUrl));
        $this->getJson('/api/me')->assertJsonPath('branding.logoUrl', $logoUrl)->assertDontSee('tokenSecret');
        $this->get('/workspace')->assertOk()->assertDontSee('sidebar-account');
        auth()->logout();
        $this->get('/branding/pgadmin.css')->assertOk()
            ->assertHeader('Content-Type', 'text/css; charset=UTF-8')
            ->assertSee('--olympra-accent: #aabbcc', false)
            ->assertSee('media/'.basename($logoUrl), false)
            ->assertSee('media/'.basename($backgroundUrl), false);
        $this->get($logoUrl)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($backgroundUrl)->assertOk();
        $this->get('/login')->assertOk()->assertSee($logoUrl, false)->assertSee($backgroundUrl, false)->assertSee('#234abc')
            ->assertDontSee('/js/orbits.js', false)
            ->assertDontSee('Achtergrond pauzeren');
        $this->get('/branding/media/not-an-image.php')->assertNotFound();
        $this->get('/branding/media/'.str_repeat('f', 64).'.png')->assertNotFound();
    }

    public function test_invalid_colors_svg_oversized_images_and_dimensions_do_not_change_settings(): void
    {
        $this->actingAs($this->admin());
        $this->postJson('/api/branding', ['primaryColor' => 'red;}</style><script>alert(1)</script>'])->assertUnprocessable()->assertJsonValidationErrors('primaryColor');
        $this->post('/api/branding', ['logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('logo');
        foreach (['logo' => 1024, 'background' => 4096] as $key => $limit) {
            $this->post('/api/branding', [$key => UploadedFile::fake()->createWithContent('too-big.png', $this->png().str_repeat('x', $limit * 1024))], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $wide = substr_replace($this->png(), pack('N', 7000), 16, 4);
        $this->post('/api/branding', ['background' => UploadedFile::fake()->createWithContent('too-wide.png', $wide)], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('background');
        $this->assertArrayNotHasKey('branding', Setting::current());
        $this->assertDirectoryDoesNotExist($this->directory);
    }

    public function test_partial_changes_and_resets_preserve_unrelated_settings(): void
    {
        $this->actingAs($this->admin());
        $saved = $this->post('/api/branding', ['primaryColor' => '#123456', 'logo' => UploadedFile::fake()->createWithContent('company.png', $this->png())], ['Accept' => 'application/json'])->assertOk();
        $this->postJson('/api/branding', ['accentColor' => '#abcdef'])->assertOk()->assertJsonPath('primaryColor', '#123456')->assertJsonPath('logoUrl', $saved->json('logoUrl'));
        $this->postJson('/api/settings', Setting::current())->assertOk();
        $this->getJson('/api/branding')->assertJsonPath('logoUrl', $saved->json('logoUrl'));
        $this->postJson('/api/branding', ['removeLogo' => true])->assertOk()->assertJsonPath('logoUrl', null)->assertJsonPath('primaryColor', '#123456');
        $this->postJson('/api/branding', ['reset' => true])->assertOk()->assertJsonPath('primaryColor', '#85dfc4')->assertJsonPath('customBackground', false);
        $this->assertSame('https://gitlab.example.test', Setting::current()['gitlabUrl']);
    }
}
