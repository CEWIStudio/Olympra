<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Bounded Engine.IO 4 / Socket.IO polling client for Kuma 2.5.x's local API. */
class KumaSocket
{
    private ?string $sid = null;

    private int $ack = 0;

    private float $deadline = 0;

    private array $answers = [];

    public array $monitors = [];

    public array $heartbeats = [];

    public array $uptime = [];

    public function open(): void
    {
        $this->ack = 0;
        $this->answers = $this->monitors = $this->heartbeats = $this->uptime = [];
        $this->deadline = microtime(true) + 25;
        $body = $this->request('GET');
        abort_unless(str_starts_with($body, '0'), 502, 'Kuma gaf geen geldige Socket.IO-handshake.');
        $handshake = json_decode(substr($body, 1), true);
        abort_unless(is_array($handshake) && preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $handshake['sid'] ?? ''), 502, 'Ongeldige Kuma-sessie.');
        $this->sid = $handshake['sid'];
        $this->request('POST', '40');
        $this->receive($this->request('GET'));
    }

    public function call(string $event, array $arguments): array
    {
        abort_unless(in_array($event, ['login', 'loginByToken', 'getMonitorList', 'add'], true), 422);
        $id = ++$this->ack;
        $this->request('POST', '42'.$id.json_encode([$event, ...$arguments], JSON_THROW_ON_ERROR));
        while (! isset($this->answers[$id])) {
            abort_if(microtime(true) > $this->deadline, 504, 'Kuma antwoordde niet tijdig.');
            $this->receive($this->request('GET'));
        }
        $result = $this->answers[$id];
        unset($this->answers[$id]);
        abort_unless(is_array($result), 502, 'Kuma gaf geen geldig antwoord.');

        return $result;
    }

    public function authenticate(string $token): void
    {
        $this->open();
        $result = $this->call('loginByToken', [$token]);
        abort_unless(($result['ok'] ?? false) === true, 502, 'De Kuma-beheerkoppeling is verlopen of ongeldig. Koppel opnieuw.');
    }

    public function close(): void
    {
        if ($this->sid !== null) {
            try {
                $this->request('POST', "41\x1e1");
            } catch (\Throwable) {
            }
            $this->sid = null;
        }
    }

    private function request(string $method, ?string $payload = null): string
    {
        abort_if($this->deadline && microtime(true) > $this->deadline, 504, 'Kuma antwoordde niet tijdig.');
        $url = rtrim(config('olympra.kuma_internal_url'), '/').'/socket.io/?'.http_build_query(['EIO' => 4, 'transport' => 'polling', 'sid' => $this->sid, 't' => bin2hex(random_bytes(5))]);
        try {
            $client = Http::timeout(5)->connectTimeout(2)->withoutRedirecting()->withOptions(['progress' => function ($total, $downloaded): void {
                abort_if($total > 8388608 || $downloaded > 8388608, 502, 'Het Kuma-antwoord is te groot.');
            }]);
            $response = $method === 'POST' ? $client->withBody($payload, 'text/plain;charset=UTF-8')->post($url) : $client->get($url);
            abort_unless($response->successful() && strlen($response->body()) <= 8388608, 502, 'De lokale Kuma-service is niet bereikbaar of weigert de verbinding.');

            return $response->body();
        } catch (ConnectionException) {
            abort(502, 'De lokale Kuma-service is niet bereikbaar.');
        }
    }

    private function receive(string $payload): void
    {
        foreach (explode("\x1e", $payload) as $packet) {
            if ($packet === '2') {
                $this->request('POST', '3');

                continue;
            }
            if (preg_match('/^43([0-9]+)(\[.*)$/s', $packet, $match)) {
                $data = json_decode($match[2], true);
                $this->answers[(int) $match[1]] = $data[0] ?? [];
            } elseif (str_starts_with($packet, '42')) {
                $event = json_decode(substr($packet, 2), true);
                if (! is_array($event)) {
                    continue;
                }
                if ($event[0] === 'monitorList' && is_array($event[1] ?? null)) {
                    abort_if(count($event[1]) > 1000, 502, 'Meer dan 1000 Kuma-monitors worden nog niet ondersteund.');
                    foreach ($event[1] as $id => $monitor) {
                        if (is_array($monitor) && ctype_digit((string) $id)) {
                            if (! is_array($monitor) || ! ctype_digit((string) $id) || (int) $id < 1) {
                                continue;
                            }
                            $this->monitors[(int) $id] = array_intersect_key($monitor, array_flip(['id', 'name', 'type', 'active', 'interval', 'isUnderMaintenance', 'hostname', 'port']));
                            $this->monitors[(int) $id]['id'] = (int) $id;
                        }
                    }
                } elseif ($event[0] === 'heartbeatList' && is_numeric($event[1] ?? null) && is_array($event[2] ?? null)) {
                    $this->heartbeats[(int) $event[1]] = array_map(fn ($beat) => is_array($beat) ? array_intersect_key($beat, array_flip(['time', 'status', 'ping'])) : [], array_slice($event[2], -100));
                } elseif ($event[0] === 'uptime' && ($event[2] ?? null) == 24 && is_numeric($event[1] ?? null) && is_numeric($event[3] ?? null)) {
                    $ratio = (float) $event[3];
                    if (is_finite($ratio) && $ratio >= 0 && $ratio <= 1) {
                        $this->uptime[(int) $event[1]] = $ratio;
                    }
                }
            }
        }
    }
}
