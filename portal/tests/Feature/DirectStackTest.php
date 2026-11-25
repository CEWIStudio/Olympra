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

    public function test_compose_keeps_required_secret_values_out_of_the_definition(): void
    {
        $plan = app(DirectStack::class)->prepare([
            'source' => 'compose',
            'compose' => <<<'YAML'
                services:
                  cloudflared:
                    image: cloudflare/cloudflared:2026.11.2
                    environment:
                      TUNNEL_TOKEN: "${CLOUDFLARED_TUNNEL_TOKEN:?Vul het token in}"
                    networks: [proxy]
                networks:
                  proxy: {}
                YAML,
            'composeSecrets' => [['key' => 'CLOUDFLARED_TUNNEL_TOKEN', 'value' => 'test-token-value']],
        ]);

        $compose = json_decode($plan['compose'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('${CLOUDFLARED_TUNNEL_TOKEN:?}', $compose['services']['cloudflared']['environment']['TUNNEL_TOKEN']);
        $this->assertStringNotContainsString('test-token-value', $plan['compose']);
        $this->assertSame(['CLOUDFLARED_TUNNEL_TOKEN' => 'test-token-value'], $plan['composeSecrets']);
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

    public function test_traefik_discovery_routes_through_a_proxy_with_no_published_ports(): void
    {
        $plan = app(DirectStack::class)->prepare([
            'source' => 'compose', 'dockerDiscovery' => true,
            'compose' => <<<'YAML'
                services:
                  traefik:
                    image: traefik:v3.6
                    command:
                      - --providers.docker.network=traefik-proxy
                    volumes:
                      - /var/run/docker.sock:/var/run/docker.sock:ro
                    networks: [proxy]
                  cloudflared:
                    image: cloudflare/cloudflared:2026.11.2
                    networks: [proxy]
                networks:
                  proxy:
                    name: traefik-proxy
                YAML,
        ]);

        $compose = json_decode($plan['compose'], true, flags: JSON_THROW_ON_ERROR);
        $traefik = $compose['services']['traefik'];
        $proxy = $compose['services']['olympra-docker-api'];
        $this->assertSame(['olympra-docker-api:/run/olympra-docker:ro'], $traefik['volumes']);
        $this->assertContains('--providers.docker.endpoint=unix:///run/olympra-docker/docker.sock', $traefik['command']);
        $this->assertContains('/var/run/docker.sock:/var/run/docker.sock:ro', $proxy['volumes']);
        $this->assertArrayNotHasKey('ports', $proxy);
        $this->assertStringContainsString('http-request deny unless read_method discovery_path', $proxy['command'][0]);
        $this->assertSame([], $plan['ports']);
        $this->assertSame([], $compose['networks']['proxy']);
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

    public function test_automatic_host_port_skips_secondary_and_observed_container_ports(): void
    {
        $user = User::factory()->create(['subject' => 'local:test']);
        $server = ManagedServer::create(['name' => 'Test', 'host' => '192.0.2.10', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        $server->forceFill(['snapshot' => ['containers' => [['Ports' => '0.0.0.0:20002-20003->80-81/tcp']]]])->save();
        Application::create(['server_id' => $server->id, 'user_id' => $user->id, 'slug' => 'example',
            'port' => 20000, 'container_port' => 80, 'engine' => 'coolify',
            'provider_data' => ['source' => 'image', 'ports' => [20000 => 80, 20001 => 81]]]);

        $port = app(StackReservations::class)->nextPort($server);
        $this->assertSame(20004, $port);

        $plan = app(DirectStack::class)->prepare([
            'source' => 'image', 'image' => 'nginx:1', 'automaticPort' => ['host' => $port, 'container' => 80],
        ]);
        $this->assertSame([20004 => 80], $plan['ports']);
    }
}
