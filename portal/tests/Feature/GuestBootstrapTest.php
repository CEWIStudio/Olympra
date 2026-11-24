<?php

namespace Tests\Feature;

use App\Services\GuestBootstrap;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class GuestBootstrapTest extends TestCase
{
    private function sshDirectory(): string
    {
        $path = sys_get_temp_dir().'/olympra-ssh-'.bin2hex(random_bytes(8));
        mkdir($path, 0700);
        config(['olympra.ssh_directory' => $path]);
        file_put_contents($path.'/ansible_ed25519.pub', 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFAKE automation');
        file_put_contents($path.'/id_ed25519.pub', 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFAKE bootstrap');
        $this->beforeApplicationDestroyed(function () use ($path): void {
            foreach (['id_ed25519.pub', 'ansible_ed25519.pub', 'known_hosts'] as $name) {
                if (is_file($path.'/'.$name)) {
                    unlink($path.'/'.$name);
                }
            }
            rmdir($path);
        });

        return $path;
    }

    public function test_guest_payload_carries_only_public_keys_and_remains_under_guest_agent_limit(): void
    {
        $this->sshDirectory();
        $script = app(GuestBootstrap::class)->script([['name' => 'alice', 'sudo' => false, 'publicKeys' => ['ssh-ed25519 AAAA user']]]);
        preg_match("/OLYMPRA_CONFIG='([^']+)'/", $script, $match);
        $data = json_decode(base64_decode($match[1]), true);
        $this->assertSame('alice', $data['users'][0]['name']);
        $this->assertSame('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFAKE bootstrap', $data['publicKey']);
        $this->assertLessThanOrEqual(65536, strlen($script));
        $this->assertStringNotContainsString('PRIVATE KEY', $script);
        $this->assertStringContainsString("install_olympra_motd <<'OLYMPRA_MOTD'", $script);
        $this->assertStringContainsString('Olympra Infrastructuurhub', $script);
    }

    public function test_guest_layout_is_explicit_and_legacy_payloads_do_not_move_existing_paths(): void
    {
        $this->sshDirectory();
        $script = app(GuestBootstrap::class)->script([], '/srv/dse');
        preg_match("/OLYMPRA_CONFIG='([^']+)'/", $script, $match);
        $data = json_decode(base64_decode($match[1]), true);
        $this->assertSame('/srv/dse', $data['vmRoot']);
        $this->assertStringContainsString('def configure', base64_decode($data['layoutHelper']));
        $this->assertLessThanOrEqual(65536, strlen($script));
        $legacy = app(GuestBootstrap::class)->script([]);
        preg_match("/OLYMPRA_CONFIG='([^']+)'/", $legacy, $match);
        $this->assertArrayNotHasKey('vmRoot', json_decode(base64_decode($match[1]), true));
    }

    public function test_agent_trusted_hostkey_updates_only_the_matching_host(): void
    {
        $path = $this->sshDirectory();
        file_put_contents($path.'/known_hosts', "10.20.30.40 ssh-ed25519 OLD\n10.99.0.1 ssh-ed25519 OTHER\n");
        app(GuestBootstrap::class)->trustHost('10.20.30.40', 'ssh-ed25519 AAAANEW host');
        $content = file_get_contents($path.'/known_hosts');
        $this->assertStringContainsString('10.99.0.1 ssh-ed25519 OTHER', $content);
        $this->assertStringContainsString('10.20.30.40 ssh-ed25519 AAAANEW host', $content);
        $this->assertStringNotContainsString('OLD', $content);
    }

    public function test_invalid_hostkey_cannot_inject_another_known_host_entry(): void
    {
        $path = $this->sshDirectory();
        file_put_contents($path.'/known_hosts', 'original');
        try {
            app(GuestBootstrap::class)->trustHost('10.20.30.40', "ssh-ed25519 AAAA\n10.99.0.1 ssh-ed25519 EVIL");
            $this->fail('Injection accepted');
        } catch (HttpException $error) {
            $this->assertSame(502, $error->getStatusCode());
        }
        $this->assertSame('original', file_get_contents($path.'/known_hosts'));
    }
}
