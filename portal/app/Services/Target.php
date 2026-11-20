<?php

namespace App\Services;

use App\Models\ManagedServer;
use Symfony\Component\Process\Process;

class Target
{
    public function run(ManagedServer $server, array $payload): array
    {
        $process = new Process(['/usr/bin/ssh', '-T', '-i', '/var/lib/olympra/.ssh/id_ed25519', '-p', (string) $server->port,
            '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=/var/lib/olympra/.ssh/known_hosts',
            '-o', 'ConnectTimeout=10', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=3', '--',
            $server->ssh_user.'@'.$server->host, '/usr/local/libexec/olympra-target']);
        $process->setTimeout(780)->setInput(json_encode($payload, JSON_THROW_ON_ERROR));
        $output = '';
        $process->run(static function (string $type, string $buffer) use (&$output, $process): void {
            if ($type === Process::OUT) {
                $output .= $buffer;
            }
            if (strlen($output) > 2 * 1024 * 1024) {
                $process->stop(0);
                throw new \RuntimeException('Targetrespons te groot.');
            }
            $process->clearOutput();
            $process->clearErrorOutput();
        });
        if (! $process->isSuccessful()) {
            throw new \RuntimeException('SSH/targettaak mislukt; geen ruwe buildoutput opgeslagen.');
        }

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
}
