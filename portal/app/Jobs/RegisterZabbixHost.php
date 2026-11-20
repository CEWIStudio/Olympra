<?php

namespace App\Jobs;

use App\Models\AuditEvent;
use App\Models\ZabbixHostRegistration;
use App\Services\ZabbixRegistration;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RegisterZabbixHost implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(public string $registrationId) {}

    public function handle(ZabbixRegistration $registration): void
    {
        $lock = Cache::lock('zabbix-registration:'.$this->registrationId, 180);
        if (! $lock->get()) {
            return;
        }
        try {
            $row = ZabbixHostRegistration::find($this->registrationId);
            if (! $row || $row->state !== 'queued') {
                return;
            }
            if (! $registration->isCurrent($row->plan)) {
                $row->update(['state' => 'cancelled', 'result' => ['error' => 'Hostregistratie uitgeschakeld of instellingen gewijzigd.']]);

                return;
            }
            $row->update(['state' => 'running']);
            $result = $registration->register($row);
            $row->update(['state' => 'registered', 'host_id' => $result['hostId'], 'result' => ['created' => $result['created']]]);
            AuditEvent::record('system:zabbix', 'zabbix.registration.succeeded', $row->id);
        } catch (\Throwable $error) {
            if (isset($row) && $row) {
                $message = $error instanceof HttpExceptionInterface ? $error->getMessage() : 'Registratie mislukt of niet bevestigd. Controleer Zabbix en de API-instellingen; er volgt geen automatische schrijfpoging.';
                $row->update(['state' => 'failed', 'result' => ['error' => $message]]);
                AuditEvent::record('system:zabbix', 'zabbix.registration.failed', $row->id);
            }
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $error): void
    {
        ZabbixHostRegistration::whereKey($this->registrationId)->whereIn('state', ['queued', 'running'])->update(['state' => 'failed', 'result' => json_encode(['error' => 'Registratieworker gestopt. Controleer Zabbix; een volgende poging controleert eerst de bestaande host.'])]);
    }
}
