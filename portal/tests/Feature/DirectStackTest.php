<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ManagedServer;
use App\Models\User;
use App\Services\DirectStack;
use App\Services\StackReservations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DirectStackTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_image_can_generate_compose_with_multiple_host_ports(): void
    {
        $plan = app(DirectStack::class)->prepare([
            'source' => 'image', 'image' => 'traefik:v3.7.0',
            'options' => "ports:\n  - '80:80'\n  - '443:443'\nvolumes:\n  - data:/config",
            'volumes' => 'data: {}',
        ]);

        $this->assertSame([80 => 80, 443 => 443], $plan['ports']);
        $compose = json_decode($plan['compose'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('traefik:v3.7.0', $compose['services']['app']['image']);
        $this->assertSame('1536m', $compose['services']['app']['mem_limit']);
        $this->assertSame(['data'], $plan['volumes']);
    }

    public function test_compose_rejects_host_path_mounts(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Koppel alleen benoemde volumes');

        app(DirectStack::class)->prepare([
            'source' => 'compose',
            'compose' => "services:\n  app:\n    image: registry.example.org/example:1\n    volumes:\n      - /opt/example:/data",
        ]);
    }

    public function test_secondary_host_ports_are_reserved_for_other_stacks(): void
    {
        $user = User::factory()->create(['subject' => 'local:test']);
        $server = ManagedServer::create(['name' => 'Test', 'host' => '192.0.2.10', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        Application::create(['server_id' => $server->id, 'user_id' => $user->id, 'slug' => 'example',
            'port' => 80, 'container_port' => 80, 'engine' => 'coolify',
            'provider_data' => ['source' => 'image', 'ports' => [80 => 80, 443 => 443]]]);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Deze hostpoort is al gereserveerd.');
        app(StackReservations::class)->assertFree($server->id, 443);
    }
}
