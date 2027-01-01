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

    public function build(Application $app, string $candidate, string $previous, string $archive): void
    {
        abort_unless(preg_match('/^[a-f0-9]{40}$/D', $previous) && strlen($archive) <= 52428800
            && str_starts_with($archive, "\x1f\x8b"), 422, 'Ongeldig of te groot bronarchief.');
        $state = $this->request($app, 'build', $candidate, $previous, $archive);
        abort_unless($state['ready'] && $state['commit'] === $previous, 409, 'De build is niet bevestigd.');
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
    private function request(Application $app, string $action, string $sha, string $previous = '', string $archive = ''): array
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
            'port' => $app->port, 'previous' => $previous], JSON_THROW_ON_ERROR)."\n".$archive);
        $process->setTimeout(match ($action) { 'inspect' => 18, 'build' => 320, default => 420 })->run();
        $data = json_decode($process->getOutput(), true);
        if ($action === 'build' && ! $process->isSuccessful()) {
            abort(409, ($data['error'] ?? '') === 'inputs'
                ? 'De bron of bouwstappen van de bewaarde laag zijn gewijzigd. Controleer de laag opnieuw.'
                : 'Images bouwen mislukt. Controleer het lokale bouwprofiel en de Dockerfiles. De actieve versie blijft behouden.');
        }
        abort_unless($process->isSuccessful() && is_bool($data['ready'] ?? null)
            && preg_match('/^[a-f0-9]{40}$/D', $data['commit'] ?? ''), 409,
            'Lokaal profiel niet bevestigd. Controleer de services, images en profielkoppeling op de server.');

        return ['commit' => $data['commit'], 'ready' => $data['ready']];
    }
}
