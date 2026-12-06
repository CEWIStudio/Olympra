<?php

namespace App\Services;

use App\Models\Application;
use App\Models\GitlabAccount;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Http;

class GitLab
{
    public function __construct(private string $base, private string $token) {}

    public static function forUser(User $user): self
    {
        $account = GitlabAccount::where('user_id', $user->id)->first();
        abort_unless($account && $account->base === Setting::current()['gitlabUrl'], 409, 'Koppel eerst je eigen GitLab-account.');

        return new self($account->base, $account->token);
    }

    public static function forApplication(Application $app): self|GitHubRepository
    {
        $config = $app->provider_data;

        return ($config['repositoryProvider'] ?? null) === 'github'
            ? new GitHubRepository($config['repository'], $config['repositoryToken'])
            : self::forUser(User::findOrFail($app->user_id));
    }

    public function file(int $project, string $path, string $sha): string
    {
        return $this->request('/projects/'.$project.'/repository/files/'.rawurlencode($path).'/raw?ref='.$sha, true);
    }

    public function rootFiles(int $project, string $sha): array
    {
        $names = [];
        for ($page = 1; $page <= 5; $page++) {
            $entries = $this->request('/projects/'.$project.'/repository/tree?per_page=100&page='.$page.'&ref='.$sha);
            foreach ($entries as $entry) {
                if (($entry['type'] ?? null) === 'blob' && is_string($entry['name'] ?? null)) {
                    $names[] = $entry['name'];
                }
            }
            if (count($entries) < 100) {
                break;
            }
        }

        return $names;
    }

    public function projectIdFromUrl(string $url): int
    {
        $base = rtrim($this->base, '/').'/';
        abort_unless(str_starts_with($url, $base), 422, 'Gebruik een HTTPS-repository-URL van GitHub of de ingestelde GitLab-server.');
        $path = preg_replace('/\.git$/D', '', substr($url, strlen($base)));
        abort_unless(preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_][A-Za-z0-9_.-]*)+$~D', $path), 422, 'Gebruik de GitLab-repository-URL zonder extra pad of parameters.');
        $project = $this->request('/projects/'.rawurlencode($path));
        abort_unless(is_int($project['id'] ?? null) && ($project['path_with_namespace'] ?? '') === $path, 422, 'GitLab heeft de repository niet bevestigd.');

        return $project['id'];
    }

    public function request(string $path, bool $binary = false): mixed
    {
        abort_if(in_array(strtolower((string) parse_url($this->base, PHP_URL_HOST)), ['github.com', 'www.github.com', 'api.github.com'], true),
            422, 'Gebruik voor GitHub het formulier Nieuwe stack uit repository.');
        $limit = $binary ? 50 * 1024 * 1024 : 2 * 1024 * 1024;
        // Bound transfer size while streaming, not only after allocation.
        $file = tmpfile();
        try {
            $response = Http::withHeaders(['PRIVATE-TOKEN' => $this->token])->timeout(45)->withoutRedirecting()
                ->withOptions(['sink' => $file, 'progress' => static function ($total, $downloaded) use ($limit): void {
                    if ($total > $limit || $downloaded > $limit) {
                        throw new \RuntimeException('GitLab-respons te groot.');
                    }
                }])->get(rtrim($this->base, '/').'/api/v4'.$path);
            abort_unless($response->successful(), 502, 'GitLab-verzoek mislukt. Controleer token en projectrechten.');
            rewind($file);
            $data = stream_get_contents($file, $limit + 1);
            if ($data === '') {
                $data = $response->body();
            }
            abort_if(strlen($data) > $limit, 502, 'GitLab-respons te groot.');

            return $binary ? $data : json_decode($data, true, flags: JSON_THROW_ON_ERROR);
        } finally {
            fclose($file);
        }
    }

    public function me(): array
    {
        return $this->request('/user');
    }

    public function project(int $id): array
    {
        $project = $this->request('/projects/'.$id);
        $repository = $project['ssh_url_to_repo'] ?? '';
        $host = parse_url($this->base, PHP_URL_HOST);
        $sshHost = str_starts_with($repository, 'ssh://') ? parse_url($repository, PHP_URL_HOST) : (preg_match('/^git@([^:]+):[A-Za-z0-9_.\/-]+\.git$/D', $repository, $match) ? $match[1] : null);
        abort_unless((int) ($project['id'] ?? 0) === $id && $sshHost && strcasecmp($host, $sshHost) === 0 && ! preg_match('/[\x00-\x20]/', $repository), 422, 'De SSH-repository moet bij de ingestelde GitLab-server horen.');

        return $project;
    }

    public function createDeployKey(int $project, string $title, string $key): int
    {
        $response = Http::withHeaders(['PRIVATE-TOKEN' => $this->token])->timeout(20)->withoutRedirecting()
            ->post(rtrim($this->base, '/').'/api/v4/projects/'.$project.'/deploy_keys', ['title' => $title, 'key' => $key, 'can_push' => false]);
        abort_unless($response->status() === 201 && is_int($response->json('id')), 502, 'Repositorysleutel registreren mislukt. Gebruik api-scope en Maintainer-rechten op dit GitLab-project.');

        return $response->json('id');
    }

    public function projects(string $search): array
    {
        return array_map(static fn ($project) => ['id' => $project['id'], 'name' => $project['path_with_namespace']],
            $this->request('/projects?membership=true&simple=true&per_page=100&order_by=last_activity_at&search='.rawurlencode(mb_substr($search, 0, 100))));
    }

    public function commit(int $project, string $revision): string
    {
        abort_unless($project > 0 && preg_match('/^[a-zA-Z0-9_.\/-]{1,160}$/D', $revision), 422, 'Ongeldig project of revision.');
        $commit = $this->request('/projects/'.$project.'/repository/commits/'.rawurlencode($revision));
        abort_unless(preg_match('/^[a-f0-9]{40}$/D', $commit['id'] ?? ''), 502);

        return $commit['id'];
    }

    public function tagForCommit(int $project, string $sha): ?string
    {
        for ($page = 1; $page <= 5; $page++) {
            $tags = $this->request('/projects/'.$project.'/repository/tags?per_page=100&page='.$page);
            abort_unless(is_array($tags) && array_is_list($tags), 502, 'GitLab gaf geen leesbare lijst met Git-tags.');
            foreach ($tags as $tag) {
                if (($tag['commit']['id'] ?? null) === $sha && is_string($tag['name'] ?? null)) {
                    return $tag['name'];
                }
            }
            if (count($tags) < 100) {
                break;
            }
        }

        return null;
    }

    public function archive(int $project, string $sha): string
    {
        return $this->request('/projects/'.$project.'/repository/archive.tar.gz?sha='.$sha, true);
    }

    public function configureHook(int $project, ?int $hookId, array $data): int
    {
        $client = Http::withHeaders(['PRIVATE-TOKEN' => $this->token])->timeout(20)->withoutRedirecting();
        $url = rtrim($this->base, '/').'/api/v4/projects/'.$project.'/hooks';
        $response = $hookId ? $client->put($url.'/'.$hookId, $data) : $client->post($url, $data);
        if ($hookId && $response->status() === 404) {
            $response = $client->post($url, $data);
        }
        abort_unless($response->successful() && is_numeric($response->json('id')), 502,
            'Webhook registreren mislukt. Gebruik een persoonlijk token met api-scope en Maintainer/Owner-rechten.');

        return (int) $response->json('id');
    }
}
