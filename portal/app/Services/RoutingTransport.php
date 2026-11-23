<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class RoutingTransport
{
    public function publicKey(): ?string
    {
        $path = config('olympra.ssh_directory').'/routing_ed25519.pub';

        return is_file($path) ? trim(file_get_contents($path)) : null;
    }

    public function createKey(): string
    {
        $directory = config('olympra.ssh_directory');
        abort_unless(is_dir($directory) && is_writable($directory), 503, 'SSH-sleutelmap ontbreekt of is niet schrijfbaar.');
        $file = $directory.'/routing_ed25519';
        if ($this->publicKey()) {
            return $this->publicKey();
        }
        abort_if(file_exists($file), 409, 'Er bestaat een onvolledige routingsleutel. Controleer de sleutelopslag.');
        $temporary = $directory.'/routing-'.bin2hex(random_bytes(12));
        abort_unless(mkdir($temporary, 0700), 503);
        try {
            $process = new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'olympra-routing', '-f', $temporary.'/key']);
            $process->setTimeout(15)->mustRun();
            chmod($temporary.'/key', 0600);
            abort_unless(rename($temporary.'/key', $file) && rename($temporary.'/key.pub', $file.'.pub'), 503);
        } finally {
            foreach (glob($temporary.'/*') ?: [] as $leftover) {
                unlink($leftover);
            }
            rmdir($temporary);
        }

        return $this->publicKey();
    }

    public function send(array $settings, array $payload): array
    {
        $directory = config('olympra.ssh_directory');
        abort_unless($this->publicKey(), 422, 'Maak eerst een aparte routingsleutel aan.');
        $hosts = tempnam(sys_get_temp_dir(), 'olympra-route-host-');
        abort_unless($hosts !== false, 503);
        try {
            chmod($hosts, 0600);
            $host = $settings['port'] === 22 ? $settings['host'] : '['.$settings['host'].']:'.$settings['port'];
            file_put_contents($hosts, $host.' '.$settings['hostKey']."\n");
            $process = new Process(['ssh', '-T', '-p', (string) $settings['port'], '-i', $directory.'/routing_ed25519',
                '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=8',
                '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'HostKeyAlgorithms=ssh-ed25519', '-o', 'UserKnownHostsFile='.$hosts, '--', 'olympra-routing@'.$settings['host'], 'olympra-routing-v1']);
            $process->setInput(json_encode($payload, JSON_THROW_ON_ERROR))->setTimeout(25)->run();
            $result = json_decode($process->getOutput(), true);
            abort_unless($process->isSuccessful() && is_array($result) && ($result['ok'] ?? false) === true, 502,
                'Traefik-route niet bevestigd. Controleer de beperkte SSH-koppeling en edge-helper; bestaande bestanden blijven behouden.');

            return $result;
        } finally {
            unlink($hosts);
        }
    }
}
