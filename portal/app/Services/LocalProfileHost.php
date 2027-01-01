<?php

namespace App\Services;

use App\Models\Application;
use App\Models\ManagedServer;
use Symfony\Component\Process\Process;

class LocalProfileHost
{
    /** @return array{commit:string,ready:bool} */
    public function inspect(Application $app, string $candidate): array
    {
        return $this->request($app, 'inspect', $candidate);
    }

    /** @return array{provider:string,commit:string} */
    public function deploy(Application $app, string $candidate, string $previous): array
    {
        abort_unless(preg_match('/^[a-f0-9]{40}$/D', $previous), 409);
        $state = $this->request($app, 'apply', $candidate, $previous);
        abort_unless($state['commit'] === $candidate, 409, 'De nieuwe versie is niet bevestigd. Controleer de actieve containers.');

        return ['provider' => 'local-compose', 'commit' => $candidate];
    }

    /** @return array{commit:string,ready:bool} */
    private function request(Application $app, string $action, string $sha, string $previous = ''): array
    {
        $server = ManagedServer::findOrFail($app->server_id);
        $config = $app->provider_data;
        abort_unless(($config['localProfile'] ?? false) === true && $app->engine === 'coolify'
            && $config['buildPack'] === 'dockercompose' && ! $app->isDirectStack()
            && ! $server->isHub() && $server->ansible_ready && $server->port === 22
            && filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && preg_match('/^[a-z0-9]{8,64}$/D', $app->provider_uuid)
            && preg_match('/^[a-f0-9]{40}$/D', $sha), 422, 'Het lokale profiel is niet gekoppeld aan een geldige stack.');
        $ssh = config('olympra.ssh_directory');
        $process = new Process(['ssh', '-T', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
            '-o', 'ConnectTimeout=6', '-o', 'IdentitiesOnly=yes', '-o', 'UserKnownHostsFile='.$ssh.'/known_hosts',
            '-i', $ssh.'/ansible_ed25519', 'olympra-automation@'.$server->host,
            'sudo -n /usr/local/libexec/olympra-local-profile '.$action.' '.$app->provider_uuid.' '.$sha]);
        $process->setInput(json_encode(['application' => $app->id, 'project' => $app->project,
            'port' => $app->port, 'previous' => $previous], JSON_THROW_ON_ERROR));
        $process->setTimeout($action === 'inspect' ? 18 : 480)->run();
        $data = json_decode($process->getOutput(), true);
        abort_unless($process->isSuccessful() && is_bool($data['ready'] ?? null)
            && preg_match('/^[a-f0-9]{40}$/D', $data['commit'] ?? ''), 409,
            'Lokaal profiel niet bevestigd. Controleer de services, images en profielkoppeling op de server.');

        return ['commit' => $data['commit'], 'ready' => $data['ready']];
    }
}
