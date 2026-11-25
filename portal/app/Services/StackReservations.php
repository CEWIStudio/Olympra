<?php

namespace App\Services;

use App\Models\Application;
use App\Models\StackMove;

class StackReservations
{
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
