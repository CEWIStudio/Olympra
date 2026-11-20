<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class ProxmoxCertificateController extends Controller
{
    protected function serviceKey(): string
    {
        return 'proxmox';
    }

    protected function directory(): string
    {
        return config('olympra.proxmox_ca_directory');
    }

    protected function settingsChanged(array &$current): void {}

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $request->validate(['certificate' => ['required', 'file', 'max:64']]);
        $pem = file_get_contents($request->file('certificate')->getRealPath());
        preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\r\n\s]+-----END CERTIFICATE-----/', $pem, $matches);
        abort_unless($matches[0] && trim(str_replace($matches[0], '', $pem)) === '', 422, 'Upload een PEM-bestand met alleen publieke CA-certificaten, zonder private key.');
        foreach ($matches[0] as $block) {
            $cert = @openssl_x509_read($block);
            $details = $cert ? openssl_x509_parse($cert) : false;
            abort_unless($details && str_contains($details['extensions']['basicConstraints'] ?? '', 'CA:TRUE') && ($details['validFrom_time_t'] ?? PHP_INT_MAX) <= time() && ($details['validTo_time_t'] ?? 0) > time(), 422, 'Het bestand bevat geen geldig, actueel CA-certificaat. Gebruik de publieke uitgevende CA, niet het servercertificaat.');
        }
        $directory = $this->directory();
        File::ensureDirectoryExists($directory, 0750);
        $name = bin2hex(random_bytes(32)).'.pem';
        $path = $directory.DIRECTORY_SEPARATOR.$name;
        File::put($path, $pem, true);
        try {
            DB::transaction(function () use ($request, $name): void {
                $current = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
                abort_unless(! empty($current[$this->serviceKey()]['url']), 422, 'Sla eerst de API-URL op.');
                $current[$this->serviceKey()]['caFile'] = $name;
                $this->settingsChanged($current);
                Setting::saveCurrent($current);
                AuditEvent::record($request->user()->subject, ($this->serviceKey() === 'proxmox' ? 'proxmox' : 'zabbix').'.ca.updated');
            });
        } catch (\Throwable $error) {
            File::delete($path);
            throw $error;
        }

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        DB::transaction(function () use ($request): void {
            $current = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            unset($current[$this->serviceKey()]['caFile']);
            $this->settingsChanged($current);
            Setting::saveCurrent($current);
            AuditEvent::record($request->user()->subject, ($this->serviceKey() === 'proxmox' ? 'proxmox' : 'zabbix').'.ca.removed');
        });

        return response()->json(['ok' => true]);
    }
}
