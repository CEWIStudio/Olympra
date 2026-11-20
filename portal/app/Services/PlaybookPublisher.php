<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class PlaybookPublisher
{
    private const FILES = [
        '.gitlab-ci.yml', 'baseline.yml', 'connection.yml', 'deploy-gitlab.yml',
        'inventory-software.yml', 'inventory.yml.example', 'managed-access.yml',
        'managed-software.yml', 'update.yml', 'validation-inventory.yml',
        'callback_plugins/olympra_result.py', 'roles/olympra_baseline/defaults/main.yml',
        'roles/olympra_baseline/tasks/main.yml', 'tasks/personal-user.yml',
        'tasks/revoke-user.yml', 'templates/zabbix-agent.conf.j2',
    ];

    public function files(): array
    {
        $root = realpath(config('olympra.ansible_directory'));
        abort_unless($root, 503, 'De meegeleverde Ansible-map ontbreekt.');
        $files = [];
        foreach (self::FILES as $path) {
            $full = $root.'/'.$path;
            abort_unless(is_file($full) && ! is_link($full) && str_starts_with(realpath($full), $root.DIRECTORY_SEPARATOR) && filesize($full) <= 262144, 503, 'Het meegeleverde Ansible-pakket is onvolledig.');
            $content = file_get_contents($full);
            abort_if($content === false, 503, 'Het meegeleverde Ansible-pakket kon niet worden gelezen.');
            $files[$path] = str_replace("\r\n", "\n", $content);
        }

        return $files;
    }

    private function client(string $token): PendingRequest
    {
        return Http::withHeaders(['PRIVATE-TOKEN' => $token])->acceptJson()->connectTimeout(3)->timeout(10)->withoutRedirecting()
            ->withOptions(['progress' => function ($total, $downloaded): void {
                abort_if($total > 524288 || $downloaded > 524288, 502, 'GitLab gaf een te groot antwoord.');
            }]);
    }

    public function inspect(string $token): array
    {
        $settings = app(PlaybookSource::class)->settings();
        $url = rtrim(Setting::current()['gitlabUrl'] ?? '', '/');
        abort_unless($settings['source'] === 'gitlab' && $settings['projectId'] && $url, 422, 'Sla eerst de GitLab-server, het Ansible-project en de branch op.');
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https' && ! parse_url($url, PHP_URL_USER) && ! parse_url($url, PHP_URL_QUERY) && ! parse_url($url, PHP_URL_FRAGMENT), 422, 'Gebruik de ingestelde HTTPS GitLab-server.');
        abort_unless($settings['accessPlaybook'] === 'managed-access.yml' && $settings['softwarePlaybook'] === 'managed-software.yml' && $settings['updatePlaybook'] === 'update.yml', 422, 'Publiceren gebruikt de standaard playbookpaden. Stel die eerst in.');
        $ref = $settings['ref'];
        abort_unless(is_string($ref) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\/-]{0,199}$/D', $ref) && ! str_contains($ref, '..') && ! str_contains($ref, '//') && ! str_ends_with($ref, '/') && ! str_ends_with($ref, '.lock'), 422, 'Ongeldige doelbranch.');
        $base = $url.'/api/v4/projects/'.(int) $settings['projectId'];
        $files = $this->files();
        try {
            $project = $this->client($token)->get($base);
            abort_unless($project->successful() && (int) $project->json('id') === (int) $settings['projectId'], 502, 'GitLab-project niet bereikbaar. Controleer project, certificaat en api-token.');
            $empty = $project->json('empty_repo') === true;
            $head = null;
            $responses = [];
            if (! $empty) {
                $branch = $this->client($token)->get($base.'/repository/branches/'.rawurlencode($ref));
                abort_unless($branch->successful() && preg_match('/^[a-f0-9]{40,64}$/D', $branch->json('commit.id') ?? ''), 422, 'De doelbranch bestaat niet of is niet leesbaar. Kies een bestaande branch; tags zijn alleen-lezen. Een leeg project mag hier zijn eerste branch krijgen.');
                $head = $branch->json('commit.id');
                $responses = Http::pool(function (Pool $pool) use ($files, $base, $head, $token): array {
                    $requests = [];
                    foreach (array_keys($files) as $path) {
                        $requests[] = $pool->as($path)->withHeaders(['PRIVATE-TOKEN' => $token])->connectTimeout(3)->timeout(10)->withoutRedirecting()
                            ->head($base.'/repository/files/'.rawurlencode($path), ['ref' => $head]);
                    }

                    return $requests;
                });
            }
        } catch (ConnectionException) {
            abort(502, 'GitLab niet bereikbaar. Controleer netwerk en certificaat; er is niet automatisch opnieuw gepubliceerd.');
        }
        $entries = [];
        foreach ($files as $path => $content) {
            $hash = hash('sha256', $content);
            $state = 'new';
            if (! $empty) {
                $response = $responses[$path] ?? null;
                abort_unless($response instanceof Response && ($response->successful() || $response->status() === 404), 502, 'Een GitLab-bestand kon niet worden gecontroleerd. Er wordt niets gepubliceerd.');
                if ($response->successful()) {
                    $state = hash_equals($hash, $response->header('X-Gitlab-Content-Sha256')) ? 'same' : 'conflict';
                }
            }
            $entries[] = ['path' => $path, 'state' => $state, 'sha256' => $hash];
        }
        $plan = ['projectId' => (int) $settings['projectId'], 'project' => (string) $project->json('path_with_namespace'),
            'branch' => $ref, 'head' => $head, 'empty' => $empty, 'files' => $entries,
            'canPublish' => ! in_array('conflict', array_column($entries, 'state'), true)];
        $plan['digest'] = hash('sha256', $url.json_encode($plan, JSON_THROW_ON_ERROR));

        return ['plan' => $plan, 'base' => $base, 'files' => $files];
    }

    public function publish(string $token, string $digest): array
    {
        $inspection = $this->inspect($token);
        $plan = $inspection['plan'];
        abort_unless(hash_equals($plan['digest'], $digest), 409, 'Project, branch of bestanden zijn gewijzigd. Controleer het overzicht opnieuw.');
        abort_unless($plan['canPublish'], 409, 'Er bestaan afwijkende bestanden. Er is niets overschreven.');
        $actions = [];
        foreach ($plan['files'] as $file) {
            if ($file['state'] === 'new') {
                $actions[] = ['action' => 'create', 'file_path' => $file['path'], 'encoding' => 'base64', 'content' => base64_encode($inspection['files'][$file['path']])];
            }
        }
        if (! $actions) {
            return ['ok' => true, 'created' => 0, 'commit' => $plan['head'], 'projectId' => $plan['projectId'], 'branch' => $plan['branch']];
        }
        try {
            $response = $this->client($token)->timeout(25)->post($inspection['base'].'/repository/commits', [
                'branch' => $plan['branch'], 'commit_message' => 'Add bundled Olympra Ansible playbooks [skip ci]', 'actions' => $actions,
            ]);
        } catch (ConnectionException) {
            abort(502, 'GitLab gaf geen bevestiging. Controleer eerst de branch of voer de bestandscontrole opnieuw uit. De commit wordt niet automatisch herhaald.');
        }
        abort_unless($response->status() === 201 && preg_match('/^[a-f0-9]{40,64}$/D', $response->json('id') ?? ''), 502, 'GitLab heeft publiceren niet bevestigd. Controleer api-scope, schrijfrechten en branchbescherming; controleer daarna opnieuw. Er is geen force-push uitgevoerd.');

        return ['ok' => true, 'created' => count($actions), 'commit' => $response->json('id'), 'projectId' => $plan['projectId'], 'branch' => $plan['branch']];
    }
}
