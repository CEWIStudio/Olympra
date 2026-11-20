<?php

namespace App\Jobs;

use App\Models\AuditEvent;
use App\Models\InfrastructureRun;
use App\Models\ManagedServer;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\Identity;
use App\Services\OpenTofuRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RunInfrastructure implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1500;

    public int $tries = 1;

    public function __construct(public string $runId, public bool $apply) {}

    /**
     * Execute the job.
     */
    public function handle(OpenTofuRunner $runner, Identity $identity): void
    {
        $run = InfrastructureRun::findOrFail($this->runId);
        $lock = Cache::lock('infrastructure:'.$run->provision_id, 1580);
        if (! $lock->get()) {
            return;
        }
        try {
            $run->refresh();
            if ($run->state !== ($this->apply ? 'queued' : 'planning')) {
                return;
            }
            $user = User::findOrFail($run->user_id);
            $identity->refresh($user, true);
            $provision = VmProvision::findOrFail($run->provision_id);
            abort_unless(ManagedServer::findOrFail($provision->server_id)->manageableBy($user), 403, 'Serverbeheerrechten zijn ingetrokken.');
            $runner->assertOwnership($provision);
            if ($this->apply) {
                abort_unless($run->expires_at?->isFuture() && hash_equals($run->connection_key ?? '', $runner->connectionKey()), 409, 'OpenTofu-plan verlopen of koppeling gewijzigd. Maak een nieuw plan.');
                $run->update(['state' => 'applying']);
                $runner->apply($provision, $run->desired, $run->id, $run->plan_hash);
                $plan = $provision->plan;
                $plan['infrastructure'] = $run->desired;
                $provision->update(['plan' => $plan]);
                $run->update(['state' => 'succeeded']);
            } else {
                $key = $runner->connectionKey();
                $result = $runner->plan($provision, $run->desired, $run->id);
                abort_unless(hash_equals($key, $runner->connectionKey()), 409, 'Proxmox-koppeling gewijzigd tijdens planning.');
                $run->update(['state' => 'ready', 'summary' => $result['summary'], 'plan_hash' => $result['hash'], 'connection_key' => $key, 'expires_at' => now()->addMinutes(15)]);
            }
            AuditEvent::record($user->subject, $this->apply ? 'infrastructure.applied' : 'infrastructure.planned', $provision->server_id);
        } catch (\Throwable $exception) {
            $error = $exception instanceof HttpExceptionInterface ? $exception->getMessage() : '';
            $run->update(['state' => 'failed', 'error' => $error ?: 'OpenTofu-actie mislukt. Controleer de VM en state; geen automatische herhaling.']);
            AuditEvent::record((string) $run->user_id, 'infrastructure.failed', $run->provision_id);
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        InfrastructureRun::whereKey($this->runId)->whereIn('state', ['planning', 'queued', 'applying'])->update(['state' => 'interrupted', 'error' => 'Worker gestopt of timeout bereikt. Controleer VM en OpenTofu-state voordat je een nieuw plan maakt.']);
    }
}
