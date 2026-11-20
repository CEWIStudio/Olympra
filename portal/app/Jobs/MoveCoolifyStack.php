<?php

namespace App\Jobs;

use App\Models\AuditEvent;
use App\Models\StackMove;
use App\Models\User;
use App\Services\Identity;
use App\Services\StackMover;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class MoveCoolifyStack implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3900;

    public int $tries = 1;

    public function __construct(public string $moveId) {}

    public function handle(StackMover $mover): void
    {
        $move = StackMove::findOrFail($this->moveId);
        if ($move->state !== 'queued') {
            return;
        }
        $locks = [];
        try {
            $user = User::findOrFail($move->user_id);
            app(Identity::class)->refresh($user, true);
            abort_unless($user->isSuperUser(), 403);
            $ids = [$move->source_id, $move->target_id];
            sort($ids);
            foreach ($ids as $id) {
                $lock = Cache::lock('server:'.$id, 4000);
                abort_unless($lock->get(), 409, 'Een betrokken server heeft al een actieve taak.');
                $locks[] = $lock;
            }
            $mover->run($move);
            AuditEvent::record($user->subject, 'stack.move.awaiting_verification', $move->id);
        } catch (\Throwable) {
            $move->refresh();
            $move->update(['result' => [...($move->result ?? []), 'failedAt' => $move->state, 'error' => 'Verhuizing onderbroken. De brondata blijven behouden. Controleer bron en doel; er wordt niets automatisch opnieuw uitgevoerd of teruggezet.'], 'state' => 'failed']);
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    public function failed(?\Throwable $exception): void
    {
        if ($move = StackMove::find($this->moveId)) {
            $move->update(['state' => 'failed', 'result' => [...($move->result ?? []), 'error' => 'Migratieworker onderbroken. Controleer bron en doel voordat je herstel uitvoert.']]);
        }
    }
}
