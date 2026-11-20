<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class KumaMetrics
{
    public function normalize(KumaSocket $socket): array
    {
        $rows = [];
        foreach ($socket->monitors as $id => $monitor) {
            if ($id < 1 || ($monitor['type'] ?? '') === 'group') {
                continue;
            }
            $beats = [];
            foreach ($socket->heartbeats[$id] ?? [] as $beat) {
                if (! is_string($beat['time'] ?? null) || ! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $beat['time'])) {
                    continue;
                }
                try {
                    $time = CarbonImmutable::parse($beat['time'], 'UTC');
                } catch (\Throwable) {
                    continue;
                }
                if ($time->gt(now()->addMinute()) || ! in_array($beat['status'] ?? null, [0, 1, 2, 3], true)) {
                    continue;
                }
                $ping = is_numeric($beat['ping'] ?? null) ? (float) $beat['ping'] : null;
                if ($ping !== null && (! is_finite($ping) || $ping < 0 || $ping > 10000000 || $beat['status'] !== 1)) {
                    $ping = null;
                }
                $beats[] = ['time' => $time, 'status' => $beat['status'], 'ping' => $ping];
            }
            usort($beats, fn ($a, $b) => $a['time'] <=> $b['time']);
            $last = $beats ? $beats[array_key_last($beats)] : null;
            $rows[$id] = ['id' => $id, 'name' => mb_substr((string) ($monitor['name'] ?? 'Monitor '.$id), 0, 200), 'type' => mb_substr((string) ($monitor['type'] ?? 'unknown'), 0, 50),
                'active' => (bool) ($monitor['active'] ?? false), 'maintenance' => (bool) ($monitor['isUnderMaintenance'] ?? false),
                'interval' => max(15, min((int) ($monitor['interval'] ?? 60), 86400)), 'status' => $last['status'] ?? null,
                'checkedAt' => $last['time'] ?? null, 'ping' => $last['ping'] ?? null, 'uptime24h' => $socket->uptime[$id] ?? null, 'beats' => $beats];
        }

        return $rows;
    }
}
