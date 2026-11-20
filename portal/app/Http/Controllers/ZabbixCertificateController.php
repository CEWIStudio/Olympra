<?php

namespace App\Http\Controllers;

use Illuminate\Support\Str;

class ZabbixCertificateController extends ProxmoxCertificateController
{
    protected function serviceKey(): string
    {
        return 'zabbixRegistration';
    }

    protected function directory(): string
    {
        return config('olympra.zabbix_ca_directory');
    }

    protected function settingsChanged(array &$current): void
    {
        $current['zabbixRegistration']['enabled'] = false;
        $current['zabbixRegistration']['verifiedKey'] = null;
        $current['zabbixRegistration']['generation'] = (string) Str::uuid();
    }
}
