<?php

namespace Tests\Feature;

use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\User;
use App\Services\ComposeImageRelease;
use App\Services\CoolifyClient;
use App\Services\CoolifyIntegration;
use App\Services\DirectStack;
use App\Services\Identity;
use App\Services\StackImageUpdates;
use App\Services\StackReservations;
use App\Services\StackVolumes;
use App\Services\Target;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class DirectStackTest extends TestCase
{
    use RefreshDatabase;

    public function test_dns_requires_both_protocols_on_the_deployment_host_and_keeps_http_primary(): void
    {
        $prepare = fn ($ports) => app(DirectStack::class)->prepare(['source' => 'compose',
            'compose' => json_encode(['services' => ['dns' => ['image' => 'technitium/dns-server:latest', 'ports' => $ports],
                'admin' => ['image' => 'nginx:alpine', 'ports' => ['25380:5380']]]])], '192.168.40.246');
        $tcp = '192.168.40.246:53:53/tcp';
        $udp = '192.168.40.246:53:53/udp';
        $result = $prepare([$tcp, $udp]);
        $this->assertSame([25380 => 5380, 53 => 53], $result['ports']);
        $this->assertSame([$tcp, $udp], json_decode($result['compose'], true)['services']['dns']['ports']);
        foreach ([[$udp], [$tcp], [$udp, $udp], [$tcp, '192.168.40.53:53:53/udp'], ['53:53/udp'], [$tcp, $udp, '53:42']] as $invalid) {
            try {
                $prepare($invalid);
                $this->fail('Invalid DNS configuration accepted');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }
    }

    public function test_compose_builds_are_classified_as_git_managed_without_a_registry_request(): void
    {
        Http::fake();
        $images = [['service' => 'entry', 'reference' => 'agentos-0.1.0', 'built' => true]];
        $this->assertSame([['service' => 'entry', 'reference' => 'agentos-0.1.0', 'state' => 'built']],
            app(StackImageUpdates::class)->check($images, []));
        Http::assertNothingSent();
    }

    public function test_registry_update_pins_the_approved_tag_and_waits_for_the_running_digest(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['subject' => 'local:admin', 'role' => 'admin']);
        $server = ManagedServer::create(['name' => 'Test', 'host' => '192.0.2.10', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [], 'coolify' => ['state' => 'ready', 'environment' => 'productie']]);
        $old = 'sha256:'.str_repeat('a', 64);
        $new = 'sha256:'.str_repeat('b', 64);
        $platform = 'sha256:'.str_repeat('c', 64);
        $reference = 'docker.n8n.io/n8nio/n8n@'.$old;
        $pinned = 'docker.n8n.io/n8nio/n8n:3.6.2@'.$new;
        $compose = json_encode(['services' => [
            'n8n' => ['image' => $reference, 'volumes' => ['data:/home/node/.n8n']],
            'db' => ['image' => 'postgres:16'],
        ], 'volumes' => ['data' => new \stdClass]], JSON_THROW_ON_ERROR);
        $stack = Application::create(['server_id' => $server->id, 'user_id' => $admin->id, 'slug' => 'n8n',
            'port' => 5678, 'engine' => 'coolify', 'provider_uuid' => 'stack123',
            'provider_data' => ['source' => 'compose', 'compose' => $compose, 'images' => [['service' => 'n8n', 'reference' => $reference],
                ['service' => 'db', 'reference' => 'postgres:16']]]]);
        Http::preventStrayRequests();
        Http::fake([
            'https://hub.docker.com/v2/repositories/n8nio/n8n/tags?*' => fn () => Http::response(['results' => [
                ['name' => '3.5.6', 'digest' => $old], ['name' => '3.6.2', 'digest' => $new],
            ]]),
            'https://hub.docker.com/v2/repositories/n8nio/n8n/tags/3.6.2' => Http::response(['digest' => $new, 'images' => [['digest' => $platform]]]),
        ]);
        $running = $this->mock(StackVolumes::class);
        $running->shouldReceive('observedImages')->andReturn(
            [], [], [['service' => 'n8n', 'reference' => $reference, 'repoDigests' => ['docker.n8n.io/n8nio/n8n@'.$old]]],
            [['service' => 'n8n', 'reference' => $pinned, 'repoDigests' => ['docker.n8n.io/n8nio/n8n@'.$platform]]],
        );
        $remote = $compose;
        $integration = $this->mock(CoolifyIntegration::class);
        $integration->shouldReceive('remote')->andReturnUsing(function () use (&$remote): array {
            return ['docker_compose_raw' => $remote, 'status' => 'running'];
        });
        $integration->shouldReceive('action')->once()->withArgs(fn (Application $app, string $action): bool => $app->is($stack) && $action === 'restart')->andReturn([]);
        $client = $this->mock(CoolifyClient::class);
        $client->shouldReceive('id')->with('stack123')->andReturn('stack123');
        $client->shouldReceive('request')->once()->withArgs(function (string $method, string $path, array $data) use (&$remote, $pinned): bool {
            $remote = base64_decode($data['docker_compose_raw'], true);
            $updated = Yaml::parse($remote);

            return $method === 'PATCH' && $path === '/services/stack123' && $data['instant_deploy'] === false
                && $updated['services']['n8n']['image'] === $pinned
                && $updated['services']['n8n']['volumes'] === ['data:/home/node/.n8n']
                && $updated['services']['db']['image'] === 'postgres:16';
        })->andReturn([]);

        $path = '/api/stacks/'.$stack->id.'/image-updates';
        $payload = ['service' => 'n8n', 'reference' => $reference, 'candidate' => '3.6.2', 'confirm' => true];
        $this->actingAs($admin)->postJson($path, [...$payload, 'candidate' => '99.0.0'])->assertConflict();
        $id = $this->postJson($path, $payload)->assertAccepted()->assertJsonPath('state', 'queued')->json('id');
        Queue::assertPushed(RunDeployment::class);
        $this->assertSame($reference, $stack->fresh()->provider_data['images'][0]['reference']);
        (new RunDeployment($id))->handle(app(Target::class), app(Identity::class));
        $job = Deployment::findOrFail($id);
        $this->assertSame('submitted', $job->state);
        $this->assertFalse(app(ComposeImageRelease::class)->confirm($stack->fresh(), $job));
        $this->assertTrue(app(ComposeImageRelease::class)->confirm($stack->fresh(), $job));
        $this->assertSame('succeeded', $job->fresh()->state);
    }

    public function test_republished_index_requires_the_same_runnable_manifests(): void
    {
        $digest = 'sha256:'.str_repeat('a', 64);
        $platform = 'sha256:'.str_repeat('b', 64);
        $pin = ['service' => 'dns', 'reference' => 'example/dns@'.$digest];
        Http::preventStrayRequests();
        Http::fake([
            'https://hub.docker.com/v2/repositories/example/dns/tags*' => Http::response(['results' => [
                ['name' => '15.2.0', 'images' => [['os' => 'linux', 'architecture' => 'amd64', 'digest' => $platform]]],
                ['name' => '15.6.2', 'digest' => 'sha256:'.str_repeat('c', 64)],
            ]]),
            'https://auth.docker.io/token*' => Http::response(['token' => 'fixture']),
            'https://registry-1.docker.io/v2/example/dns/manifests/*' => Http::response(['manifests' => [
                ['platform' => ['os' => 'linux', 'architecture' => 'amd64'], 'digest' => $platform],
            ]], 200, ['Docker-Content-Digest' => $digest]),
        ]);
        $result = app(StackImageUpdates::class)->check([$pin], [])[0];
        $this->assertSame('15.2.0', $result['currentTag']);
        $this->assertSame('15.6.2', $result['candidate']);
    }

    public function test_pinned_digests_find_stable_tags_and_remember_a_verified_channel(): void
    {
        $pinned = 'sha256:'.str_repeat('a', 64);
        $other = 'sha256:'.str_repeat('b', 64);
        $tags = [
            ['name' => 'latest', 'digest' => $pinned],
            ['name' => '3.5.6', 'digest' => $pinned],
            ['name' => '3.5.7', 'digest' => $other],
            ['name' => '4.0.0', 'digest' => $other],
        ];
        Http::preventStrayRequests();
        Http::fake([
            'https://hub.docker.com/v2/repositories/n8nio/n8n/tags*' => Http::response(['results' => $tags, 'next' => null]),
            'https://ghcr.io/token*' => fn () => Http::response(['token' => 'fixture']),
            'https://ghcr.io/v2/example/lemonade/tags/list*' => Http::response(['tags' => ['v2026.50.10', 'v2026.50.11']]),
            'https://ghcr.io/v2/example/lemonade/manifests/v2026.50.11' => Http::response(['schemaVersion' => 2], 200, ['Docker-Content-Digest' => $other]),
            'https://ghcr.io/v2/example/lemonade/manifests/v2026.50.10' => Http::response(['schemaVersion' => 2], 200, ['Docker-Content-Digest' => $pinned]),
            'https://ghcr.io/v2/example/webui/tags/list*' => Http::response(['tags' => ['latest', 'main']]),
            'https://ghcr.io/v2/example/webui/manifests/stable' => Http::response([], 404),
            'https://ghcr.io/v2/example/webui/manifests/latest' => Http::sequence()
                ->push(['schemaVersion' => 2], 200, ['Docker-Content-Digest' => $pinned])
                ->push(['schemaVersion' => 2], 200, ['Docker-Content-Digest' => $other]),
        ]);
        $images = [
            ['service' => 'n8n', 'reference' => 'docker.n8n.io/n8nio/n8n@'.$pinned],
            ['service' => 'lemonade', 'reference' => 'ghcr.io/example/lemonade@'.$pinned],
            ['service' => 'webui', 'reference' => 'ghcr.io/example/webui@'.$pinned],
        ];
        $updates = app(StackImageUpdates::class);
        $this->assertSame([
            $images[0] + ['state' => 'version', 'currentTag' => '3.5.6', 'candidate' => '3.5.7'],
            $images[1] + ['state' => 'version', 'currentTag' => 'v2026.50.10', 'candidate' => 'v2026.50.11'],
            $images[2] + ['state' => 'current', 'currentTag' => 'latest'],
        ], $updates->check($images, []));
        $this->assertSame([$images[2] + ['state' => 'digest', 'currentTag' => 'latest']], $updates->check([$images[2]], []));
    }

    public function test_image_updates_use_all_compose_services_and_the_running_image_digest(): void
    {
        $admin = User::factory()->create(['subject' => 'local:admin', 'role' => 'admin']);
        $server = ManagedServer::create(['name' => 'Test', 'host' => '192.0.2.10', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => []]);
        $plan = app(DirectStack::class)->prepare([
            'source' => 'compose',
            'compose' => "services:\n  web:\n    image: nginx:1.28.0\n  worker:\n    image: ghcr.io/example/worker:main\n  db:\n    image: redis:7\n  private:\n    image: internal.example/app:latest\n",
        ]);
        $stack = Application::create(['server_id' => $server->id, 'user_id' => $admin->id, 'slug' => 'updates',
            'port' => 80, 'engine' => 'coolify', 'provider_uuid' => 'stack123',
            'provider_data' => ['source' => 'compose', ...$plan]]);
        $running = 'sha256:'.str_repeat('a', 64);
        $changed = 'sha256:'.str_repeat('b', 64);
        $this->mock(StackVolumes::class)->shouldReceive('observedImages')->once()->andReturn([
            ['service' => 'worker', 'reference' => 'ghcr.io/example/worker:main', 'repoDigests' => ['ghcr.io/example/worker@'.$running]],
            ['service' => 'db', 'reference' => 'redis:7', 'repoDigests' => ['redis@'.$running]],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://auth.docker.io/token*' => fn () => Http::response(['token' => 'fixture']),
            'https://ghcr.io/token*' => Http::response(['token' => 'fixture']),
            'https://registry-1.docker.io/v2/library/nginx/manifests/1.28.0' => Http::response(['schemaVersion' => 2], 200, ['Docker-Content-Digest' => $running]),
            'https://registry-1.docker.io/v2/library/nginx/tags/list*' => Http::response(['tags' => ['1.28.1', '1.29.2', '1.30.0-rc.1', '2.0.0']]),
            'https://ghcr.io/v2/example/worker/manifests/main' => Http::response(['schemaVersion' => 2], 200, ['Docker-Content-Digest' => $changed]),
            'https://registry-1.docker.io/v2/library/redis/manifests/7' => Http::response(['schemaVersion' => 2], 200, ['Docker-Content-Digest' => $running]),
        ]);

        $this->actingAs($admin)->getJson('/api/stacks/'.$stack->id.'/image-updates')->assertOk()
            ->assertExactJson(['images' => [
                ['service' => 'web', 'reference' => 'nginx:1.28.0', 'state' => 'version', 'candidate' => '1.29.2'],
                ['service' => 'worker', 'reference' => 'ghcr.io/example/worker:main', 'state' => 'digest', 'currentTag' => 'main'],
                ['service' => 'db', 'reference' => 'redis:7', 'state' => 'current'],
                ['service' => 'private', 'reference' => 'internal.example/app:latest', 'state' => 'unsupported'],
            ]]);
        $viewer = User::factory()->create(['subject' => 'local:viewer', 'role' => 'viewer']);
        $this->actingAs($viewer)->getJson('/api/stacks/'.$stack->id.'/image-updates')->assertNotFound();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'internal.example'));
    }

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
