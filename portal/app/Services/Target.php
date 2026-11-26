<?php

namespace App\Services;

use App\Models\ManagedServer;
use Symfony\Component\Process\Process;

class Target
{
    private function process(ManagedServer $server, array $payload): Process
    {
        $process = new Process(['/usr/bin/ssh', '-T', '-i', '/var/lib/olympra/.ssh/id_ed25519', '-p', (string) $server->port,
            '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=/var/lib/olympra/.ssh/known_hosts',
            '-o', 'ConnectTimeout=10', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=3', '--',
            $server->ssh_user.'@'.$server->host, '/usr/local/libexec/olympra-target']);
        $process->setTimeout(780)->setInput(json_encode($payload, JSON_THROW_ON_ERROR));

        return $process;
    }

    public function releaseImageStream(ManagedServer $server, string $releaseId): Process
    {
        return $this->process($server, ['action' => 'read-release-image', 'releaseId' => $releaseId])->disableOutput();
    }

    public function run(ManagedServer $server, array $payload): array
    {
        $process = $this->process($server, $payload);
        $output = '';
        $errorOutput = '';
        $inventory = ($payload['action'] ?? '') === 'inventory';
        $process->run(static function (string $type, string $buffer) use (&$output, &$errorOutput, $process, $inventory): void {
            if ($type === Process::OUT) {
                $output .= $buffer;
            } elseif ($inventory && strlen($errorOutput) < 4096) {
                $errorOutput .= substr($buffer, 0, 4096 - strlen($errorOutput));
            }
            if (strlen($output) > 2 * 1024 * 1024) {
                $process->stop(0);
                throw new \RuntimeException('Targetrespons te groot.');
            }
            $process->clearOutput();
            $process->clearErrorOutput();
        });
        if (! $process->isSuccessful()) {
            if ($inventory) {
                $error = strtolower($errorOutput);
                abort(502, match (true) {
                    str_contains($error, 'remote host identification has changed') => 'De SSH-hostsleutel is gewijzigd. Controleer de nieuwe vingerafdruk op de VM.',
                    str_contains($error, 'no ed25519 host key is known'), str_contains($error, 'host key verification failed') => 'De SSH-hostsleutel is onbekend of wordt geweigerd. Verifieer de vingerafdruk op de VM en registreer die op de Olympra-hub.',
                    str_contains($error, 'permission denied') => 'Het technische SSH-account accepteert de Olympra-sleutel niet. Controleer het account en de publieke sleutel.',
                    str_contains($error, 'connection refused'), str_contains($error, 'timed out'), str_contains($error, 'no route to host') => 'De SSH-poort is niet bereikbaar vanaf de Olympra-hub. Controleer het IP-adres, de poort en de firewall.',
                    default => 'De SSH-inventarisatie kon niet worden opgehaald. Controleer of de Olympra-targethelper op de VM werkt.',
                });
            }
            throw new \RuntimeException('SSH/targettaak mislukt; geen ruwe buildoutput opgeslagen.');
        }

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
}
