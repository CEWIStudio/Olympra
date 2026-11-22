<?php

namespace App\Services;

use App\Models\Application;
use App\Models\User;
use Symfony\Component\Process\Process;

class StackSafety
{
    public function verify(Application $app, string $sha): array
    {
        $config = $app->provider_data;
        $gitlab = GitLab::forUser(User::findOrFail($app->user_id));
        $path = ltrim($config['path'], '/');
        $content = $gitlab->request('/projects/'.$app->project.'/repository/files/'.rawurlencode($path).'/raw?ref='.$sha, true);
        abort_unless(is_string($content) && strlen($content) <= 131072 && ! str_contains($content, "\0"), 422, 'Het buildbestand ontbreekt of is te groot.');
        if ($config['buildPack'] === 'dockercompose') {
            $policy = [];
            if (! empty($config['resources'])) {
                $policy = ['budget' => app(StackResources::class)->validate($config['resources']), 'environment' => app(StackResources::class)->environment($app)];
            }
            if (! empty($config['catalog'])) {
                $policy['expected'] = app(StackCatalog::class)->compose($config['catalog'], $config['databaseMode']);
                $dockerfile = $gitlab->request('/projects/'.$app->project.'/repository/files/Dockerfile/raw?ref='.$sha, true);
                abort_unless(is_string($dockerfile) && strlen($dockerfile) <= 131072 && ! preg_match('/^\s*#\s*syntax\s*=/mi', $dockerfile), 422, 'De catalogus vereist een eigen Dockerfile in de repository-root zonder externe frontend.');
            }
            $process = new Process([config('olympra.stack_python'), resource_path('provisioning/validate-stack.py'), (string) $app->port, json_encode($policy, JSON_THROW_ON_ERROR)]);
            $process->setInput($content)->setTimeout(10)->run();
            $result = json_decode($process->getOutput(), true);
            abort_unless($process->isSuccessful() && ($result['ok'] ?? false), 422, 'Compose afgewezen: '.($result['error'] ?? 'veiligheidscontrole mislukt.'));

            return $result;
        }
        abort_unless($config['buildPack'] === 'dockerfile', 422);
        app(StackResources::class)->native($app);
        abort_if(preg_match('/^\s*#\s*syntax\s*=/mi', $content), 422, 'Externe Dockerfile-frontends zijn niet toegestaan op een gedeelde host.');

        return ['ok' => true, 'services' => 1, 'volumes' => []];
    }
}
