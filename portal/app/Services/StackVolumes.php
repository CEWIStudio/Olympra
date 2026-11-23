<?php

namespace App\Services;

use App\Models\ManagedServer;
use Symfony\Component\Process\Process;

class StackVolumes
{
    private const LIMIT = 4294967296;

    private function process(ManagedServer $server, array $arguments): Process
    {
        abort_unless(filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $server->port === 22 && $server->ansible_ready, 422, 'Ongeldige beheerde migratiehost.');
        foreach ($arguments as $argument) {
            abort_unless(is_string($argument) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $argument), 422, 'Ongeldige migratieparameter.');
        }
        $ssh = config('olympra.ssh_directory');
        $command = 'sudo -n /usr/local/libexec/olympra-stack-volumes '.implode(' ', $arguments);
        $process = new Process(['ssh', '-T', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=10',
            '-o', 'IdentitiesOnly=yes', '-o', 'UserKnownHostsFile='.$ssh.'/known_hosts', '-i', $ssh.'/ansible_ed25519', 'olympra-automation@'.$server->host, $command]);
        $process->setTimeout(900);

        return $process;
    }

    private function json(Process $process): array
    {
        $process->run();
        $data = json_decode($process->getOutput(), true);
        abort_unless($process->isSuccessful() && is_array($data), 502, 'Volumetaak mislukt. Controleer de beschermde migratiebestanden op de betrokken VM; er wordt niets automatisch verwijderd of herhaald.');

        return $data;
    }

    public function inspect(ManagedServer $server, string $application): array
    {
        return $this->json($this->process($server, ['inspect', $application]));
    }

    public function observedImages(ManagedServer $server, string $application): ?array
    {
        try {
            $process = $this->process($server, ['images', $application])->setTimeout(5);

            return $this->json($process)['images'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function capabilities(ManagedServer $server): array
    {
        return $this->json($this->process($server, ['capabilities']));
    }

    public function transfer(ManagedServer $source, ManagedServer $target, string $sourceApp, string $targetApp, string $moveId): array
    {
        $metadata = $this->json($this->process($source, ['export', $sourceApp, $moveId]));
        abort_unless(is_int($metadata['bytes'] ?? null) && $metadata['bytes'] > 0 && $metadata['bytes'] <= self::LIMIT && preg_match('/^[a-f0-9]{64}$/D', $metadata['sha256'] ?? ''), 502, 'Ongeldige archiefcontrole.');
        $root = config('olympra.stack_moves_directory');
        if (! is_dir($root)) {
            mkdir($root, 0700, true);
        }
        abort_if(is_link($root), 503, 'Ongeldige migratieopslag.');
        abort_unless(disk_free_space($root) > $metadata['bytes'] + 104857600, 422, 'Onvoldoende tijdelijke schijfruimte op de hub.');
        $directory = $root.'/'.$moveId;
        abort_unless(! file_exists($directory) && mkdir($directory, 0700), 409, 'Er bestaan al beschermde migratiebestanden.');
        $file = $directory.'/volumes.tar';
        $stream = fopen($file, 'xb');
        chmod($file, 0600);
        $bytes = 0;
        try {
            $process = $this->process($source, ['read', $moveId]);
            $process->disableOutput();
            $process->run(function (string $type, string $chunk) use ($stream, &$bytes, $metadata): void {
                if ($type !== Process::OUT) {
                    return;
                }
                $bytes += strlen($chunk);
                abort_if($bytes > $metadata['bytes'], 502, 'Archief is groter dan bevestigd.');
                abort_unless(fwrite($stream, $chunk) === strlen($chunk), 503, 'Migratiearchief kon niet worden opgeslagen.');
            });
            abort_unless($process->isSuccessful(), 502, 'Archiefoverdracht is niet bevestigd.');
        } finally {
            fclose($stream);
        }
        abort_unless($bytes === $metadata['bytes'] && hash_equals($metadata['sha256'], hash_file('sha256', $file)), 502, 'Archiefchecksum komt niet overeen.');
        $input = fopen($file, 'rb');
        try {
            $upload = $this->process($target, ['receive', $moveId, (string) $metadata['bytes'], $metadata['sha256']]);
            $upload->setInput($input);
            $this->json($upload);
        } finally {
            fclose($input);
        }
        $result = $this->json($this->process($target, ['restore', $moveId, $targetApp]));
        abort_unless(($result['ok'] ?? false) === true, 502, 'Volumerestore is niet bevestigd.');

        return ['sha256' => $metadata['sha256'], 'bytes' => $metadata['bytes'], 'volumes' => $result['volumes']];
    }
}
