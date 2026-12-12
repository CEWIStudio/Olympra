<?php

namespace App\Jobs;

use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\User;
use App\Services\AnsibleRunner;
use App\Services\AutomaticSshAccess;
use App\Services\Identity;
use App\Services\PlaybookSource;
use App\Services\VmManagementTarget;
use App\Services\ZabbixRegistration;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RunManagement implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1400;

    public int $tries = 120;

    public int $maxExceptions = 1;

    public function __construct(public string $runId) {}

    public function handle(AnsibleRunner $runner, VmManagementTarget $target): void
    {
        $run = ManagementRun::findOrFail($this->runId);
        $lock = Cache::lock('vm-management:'.$run->server_id, 1480);
        if (! $lock->get()) {
            $this->release(15);

            return;
        }
        try {
            $run->refresh();
            if ($run->state !== 'queued') {
                return;
            }
            $server = ManagedServer::findOrFail($run->server_id);
            abort_if($server->retiring_at, 409, 'Deze VM wordt verwijderd.');
            $plan = $run->plan;
            if ($run->system_access) {
                abort_unless($run->action === 'access' && $run->user_id === null, 403, 'Ongeldige systeem-SSH-taak.');
                $actor = null;
                $actorSubject = 'system:ssh-policy';
                $policy = app(AutomaticSshAccess::class);
                if (! hash_equals($plan['policyHash'] ?? '', $policy->fingerprint($policy->grants($server)))) {
                    $run->update(['state' => 'superseded']);
                    AutomaticSshAccess::changed();

                    return;
                }
            } else {
                $actor = User::findOrFail($run->user_id);
                app(Identity::class)->refresh($actor, true);
                abort_unless($server->external_vmid !== null && $run->action === 'prepare'
                    ? $server->canPrepareExistingSsh($actor) : $server->softwareManageableBy($actor), 403, 'Serverbeheerrechten zijn ingetrokken.');
                $actorSubject = $actor->subject;
                if ($run->action === 'access') {
                    $run->update(['state' => 'superseded']);
                    AutomaticSshAccess::changed();

                    return;
                }
            }
            app(PlaybookSource::class)->assertCompatible($plan['source']);
            if ($run->action === 'software' && $server->software_revision !== ($plan['profileRevision'] ?? 0)) {
                $run->update(['state' => 'superseded']);

                return;
            }
            if ($run->action === 'access' && $server->ssh_sync_revision !== $plan['revision']) {
                $run->update(['state' => 'superseded']);

                return;
            }
            $run->update(['state' => 'running']);
            abort_if($server->external_vmid !== null && ! in_array($run->action, ['prepare', 'access', 'software', 'update'], true), 403);
            if ($run->action === 'prepare') {
                $target->prepare($server);
            } else {
                abort_unless($server->ansible_ready, 422, 'Initialiseer eerst de Ansible-beheerverbinding op deze VM.');
                $target->inspect($server, $server->external_vmid !== null && $run->action !== 'access');
            }
            if ($run->action === 'access') {
                $server->update(['ssh_sync_state' => 'running']);
            }
            $profile = $plan['profile'] ?? [];
            if ($run->action === 'software' && ($plan['component'] ?? null) === 'zabbix') {
                $profile['packages'] = [];
            }
            $result = $runner->run($server, $run->action, $plan['source'], $profile, (bool) ($plan['reboot'] ?? false));
            if ($run->action === 'prepare') {
                $server->update(['ansible_ready' => true]);
                AutomaticSshAccess::changed();
            }
            if ($run->action === 'access') {
                $policy = app(AutomaticSshAccess::class);
                if (! hash_equals($plan['policyHash'] ?? '', $policy->fingerprint($policy->grants($server->fresh())))) {
                    $run->update(['state' => 'superseded']);
                    ManagedServer::whereKey($server->id)->where('ssh_sync_revision', $plan['revision'])->update(['ssh_sync_state' => 'queued']);
                    AutomaticSshAccess::changed();

                    return;
                }
                ManagedServer::whereKey($server->id)->where('ssh_sync_revision', $plan['revision'])->update(['ssh_sync_state' => 'applied']);
            }
            $run->update(['state' => 'succeeded', 'result' => $result]);
            AuditEvent::record($actorSubject, 'ansible.'.$run->action.'.succeeded', $run->id);
            if ($run->action === 'software' && ($plan['component'] ?? null) !== 'packages' && ! empty($profile['zabbix']['enabled'])) {
                app(ZabbixRegistration::class)->queueAfterInstall($server);
            }
        } catch (\Throwable $error) {
            $message = $error instanceof HttpExceptionInterface ? $error->getMessage() : 'Ansible-taak mislukt. Controleer configuratie, verbinding en playbookbron.';
            $run->update(['state' => 'failed', 'result' => ['error' => $message]]);
            if ($run->action === 'access') {
                ManagedServer::whereKey($run->server_id)->where('ssh_sync_revision', $run->plan['revision'])->update(['ssh_sync_state' => 'failed']);
            }
            AuditEvent::record($run->system_access ? 'system:ssh-policy' : (string) $run->user_id, 'ansible.'.$run->action.'.failed', $run->id);
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $run = ManagementRun::find($this->runId);
        if ($run && $run->action === 'access') {
            ManagedServer::whereKey($run->server_id)->where('ssh_sync_revision', $run->plan['revision'])->update(['ssh_sync_state' => 'failed']);
        }
        ManagementRun::whereKey($this->runId)->whereIn('state', ['queued', 'running'])->update(['state' => 'failed', 'result' => json_encode(['error' => 'Ansible-worker gestopt of timeout. Controleer de VM voordat je opnieuw start.'])]);
    }
}
