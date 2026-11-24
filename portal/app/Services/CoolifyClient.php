<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class CoolifyClient
{
    public function settings(): array
    {
        return array_replace(['enabled' => false, 'token' => '', 'installation' => ''], Setting::current()['coolify'] ?? []);
    }

    public function origin(): string
    {
        return hash('sha256', config('olympra.coolify_url').'|'.$this->settings()['installation']);
    }

    public function id(mixed $id): string
    {
        abort_unless(is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id), 502, 'Coolify gaf geen geldig resourcekenmerk.');

        return $id;
    }

    public function request(string $method, string $path, array $data = [], bool $allowMissing = false): mixed
    {
        $settings = $this->settings();
        abort_unless($settings['enabled'] && $settings['token'], 422, 'Schakel de lokale Coolify-koppeling eerst in.');
        $url = config('olympra.coolify_url');
        abort_unless($url === 'http://coolify:8080', 503, 'Coolify moet via het interne hubnetwerk worden benaderd.');
        try {
            $response = Http::withToken($settings['token'])->withHeaders(['Accept-Encoding' => 'identity'])->acceptJson()->connectTimeout(3)->timeout(25)->withoutRedirecting()
                ->withOptions(['progress' => function ($total, $downloaded): void {
                    abort_if($total > 2097152 || $downloaded > 2097152, 502, 'Coolify-antwoord is te groot.');
                }])->send($method, $url.'/api/v1'.$path, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException) {
            abort(502, 'Coolify is niet bereikbaar. Controleer de lokale service. Wijzigingen worden niet automatisch herhaald.');
        }
        if ($allowMissing && $response->status() === 404) {
            return null;
        }
        abort_if($method === 'DELETE' && $response->forbidden(), 403,
            'Coolify weigert het verwijderen. Controleer het delete-recht van het Olympra-servicetoken.');
        abort_unless($response->successful(), 502, 'Coolify-verzoek geweigerd. Controleer service, API-rechten en de taakstatus; er is geen automatische herhaling.');
        abort_if(strlen($response->body()) > 2097152, 502, 'Coolify-antwoord is te groot.');

        return $response->json() ?? $response->body();
    }

    public function assertOrigin(?array $data): void
    {
        abort_unless(($data['origin'] ?? '') === $this->origin(), 409, 'De Coolify-installatie is gewijzigd. Bestaande resources worden niet automatisch overgenomen.');
    }
}
