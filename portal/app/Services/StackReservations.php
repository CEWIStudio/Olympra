<?php

namespace App\Services;

use App\Models\Application;
use App\Models\ManagedServer;
use App\Models\StackMove;

class StackReservations
{
    public function nextPort(ManagedServer $server): int
    {
        $apps = Application::where('server_id', $server->id);
        $occupied = array_fill_keys((clone $apps)->whereNotNull('port')->pluck('port')->all(), true);
        foreach ($apps->whereNull('project')->cursor() as $app) {
            foreach (array_keys($app->provider_data['ports'] ?? []) as $port) {
                $occupied[$port] = true;
            }
        }
        $moves = StackMove::where('target_id', $server->id)->whereNotIn('state', ['planned', 'completed', 'cancelled']);
        foreach ($moves->pluck('target_port') as $port) {
            $occupied[$port] = true;
        }
        $snapshot = $server->snapshot ?? [];
        foreach ([...($snapshot['containers'] ?? []), ...($snapshot['systemDocker']['containers'] ?? [])] as $container) {
            preg_match_all('/:(\d+)(?:-(\d+))?->/', (string) ($container['Ports'] ?? ''), $matches, PREG_SET_ORDER);
            foreach ($matches as $mapping) {
                for ($port = max(20000, (int) $mapping[1]); $port <= min(40000, (int) ($mapping[2] ?? $mapping[1])); $port++) {
                    $occupied[$port] = true;
                }
            }
        }
        for ($port = 20000; $port <= 40000; $port++) {
            if (! isset($occupied[$port])) {
                return $port;
            }
        }

        abort(409, 'Op deze VM zijn alle automatische hostpoorten bezet.');
    }

    public function assertFree(string $serverId, int $port, ?string $exceptMove = null): void
    {
        abort_if(Application::where('server_id', $serverId)->where('port', $port)->exists(), 409, 'Deze hostpoort is al gereserveerd.');
        foreach (Application::where('server_id', $serverId)->whereNull('project')->cursor() as $application) {
            abort_if(isset($application->provider_data['ports'][$port]), 409, 'Deze hostpoort is al gereserveerd.');
        }
        $moves = StackMove::where('target_id', $serverId)->where('target_port', $port)->whereNotIn('state', ['planned', 'completed', 'cancelled']);
        if ($exceptMove) {
            $moves->whereKeyNot($exceptMove);
        }
        abort_if($moves->exists(), 409, 'Deze hostpoort is gereserveerd voor een stackverhuizing.');
    }
}
