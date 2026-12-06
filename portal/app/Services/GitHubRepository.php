<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class GitHubRepository
{
    private const ARCHIVE_LIMIT = 50 * 1024 * 1024;

    public function __construct(private string $repository, private string $token) {}

    private function request(string $method, string $path, string $operation, array $data = []): array
    {
        $response = Http::withToken($this->token)->withHeaders(['User-Agent' => 'Olympra'])->accept('application/vnd.github+json')->withoutRedirecting()
            ->connectTimeout(5)->timeout(20)->withOptions(['progress' => static function ($total, $downloaded): void {
                abort_if(max($total, $downloaded) > 2097152, 422, 'GitHub-respons is te groot.');
            }])->send($method, 'https://api.github.com/repos/'.$this->repository.$path,
                $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        if (! $response->successful()) {
            $status = $response->status();
            $detail = match ($status) {
                401 => 'Het token is ongeldig of verlopen.',
                403 => $response->header('X-RateLimit-Remaining') === '0'
                    ? 'De GitHub-limiet voor API-verzoeken is bereikt.'
                    : 'Controleer de tokenrechten en eventuele goedkeuring door de organisatie.',
                404 => 'GitHub vindt dit onderdeel niet of het token heeft er geen toegang toe.',
                429 => 'GitHub beperkt tijdelijk het aantal API-verzoeken.',
                default => 'Controleer de beschikbaarheid van GitHub en probeer opnieuw.',
            };
            abort(422, 'GitHub kon '.$operation.' niet uitvoeren (HTTP '.$status.'). '.$detail);
        }
        $result = $response->json();
        abort_unless(is_array($result), 502, 'GitHub gaf geen leesbaar antwoord voor '.$operation.'.');

        return $result;
    }

    public function project(?int $id = null): array
    {
        $project = $this->request('GET', '', 'de repository openen');
        abort_unless(is_int($project['id'] ?? null) && ($id === null || $id === $project['id'])
            && strcasecmp($project['full_name'] ?? '', $this->repository) === 0, 409, 'De GitHub-repository is gewijzigd.');
        $project['ssh_url_to_repo'] = 'git@github.com:'.$this->repository.'.git';

        return $project;
    }

    public function commit(int $project, string $revision): string
    {
        $this->project($project);
        $commit = $this->request('GET', '/commits/'.rawurlencode($revision), 'de branch of commit opzoeken');
        abort_unless(preg_match('/^[a-f0-9]{40}$/D', $commit['sha'] ?? ''), 422, 'GitHub gaf geen geldige commit terug.');

        return $commit['sha'];
    }

    public function tagForCommit(int $project, string $sha): ?string
    {
        $this->project($project);
        for ($page = 1; $page <= 5; $page++) {
            $tags = $this->request('GET', '/tags', 'Git-tags ophalen', ['per_page' => 100, 'page' => $page]);
            abort_unless(array_is_list($tags), 502, 'GitHub gaf geen leesbare lijst met Git-tags.');
            foreach ($tags as $tag) {
                if (($tag['commit']['sha'] ?? null) === $sha && is_string($tag['name'] ?? null)) {
                    return $tag['name'];
                }
            }
            if (count($tags) < 100) {
                break;
            }
        }

        return null;
    }

    public function file(int $project, string $path, string $sha): string
    {
        $this->project($project);
        $file = $this->request('GET', '/contents/'.implode('/', array_map('rawurlencode', explode('/', $path))), 'het buildbestand uitlezen', ['ref' => $sha]);
        $content = ($file['encoding'] ?? null) === 'base64' && is_string($file['content'] ?? null) && ($file['type'] ?? null) === 'file'
            ? base64_decode($file['content'], true) : false;
        abort_unless(is_string($content), 422, 'Het GitHub-buildbestand is niet leesbaar.');

        return $content;
    }

    public function rootFiles(int $project, string $sha): array
    {
        $this->project($project);
        $entries = $this->request('GET', '/contents', 'de repositorybestanden ophalen', ['ref' => $sha]);

        return array_values(array_column(array_filter($entries, fn ($entry) => is_array($entry) && ($entry['type'] ?? null) === 'file'), 'name'));
    }

    public function archive(int $project, string $sha): string
    {
        abort_unless(preg_match('/^[a-f0-9]{40}$/D', $sha), 422, 'Kies een exacte GitHub-commit.');
        $this->project($project);
        $redirect = Http::withToken($this->token)->withUserAgent('Olympra')->accept('application/vnd.github+json')
            ->withoutRedirecting()->connectTimeout(5)->timeout(15)
            ->get('https://api.github.com/repos/'.$this->repository.'/tarball/'.$sha);
        $url = $redirect->header('Location');
        $parts = parse_url((string) $url);
        abort_unless($redirect->status() === 302 && is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') === 'codeload.github.com'
            && ! array_intersect(['user', 'pass', 'port', 'fragment'], array_keys($parts)),
            422, 'GitHub gaf geen veilige archieflocatie terug.');
        try {
            $response = Http::withUserAgent('Olympra')->withHeaders(['Accept-Encoding' => 'identity'])->withoutRedirecting()
                ->connectTimeout(5)->timeout(90)->withOptions(['progress' => static function ($total, $downloaded): void {
                    abort_if(max($total, $downloaded) > self::ARCHIVE_LIMIT, 422, 'Het bronarchief is te groot.');
                }])->get($url);
        } catch (ConnectionException) {
            abort(502, 'GitHub-bronarchief ophalen mislukt.');
        }
        $archive = $response->body();
        abort_unless($response->successful() && strlen($archive) <= self::ARCHIVE_LIMIT && str_starts_with($archive, "\x1f\x8b"),
            422, 'GitHub gaf geen geldig gzip-bronarchief terug.');

        return $archive;
    }

    public function createDeployKey(int $project, string $title, string $key): int
    {
        $this->project($project);
        $result = $this->request('POST', '/keys', 'de deploysleutel registreren', ['title' => $title, 'key' => $key, 'read_only' => true]);
        abort_unless(is_int($result['id'] ?? null), 502, 'GitHub heeft de deploysleutel niet bevestigd.');

        return $result['id'];
    }
}
