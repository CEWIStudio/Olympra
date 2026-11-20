<?php

namespace App\Services;

class SoftwareProfile
{
    public static function rules(string $prefix = ''): array
    {
        return [$prefix.'packages' => 'present|array|max:30', $prefix.'packages.*' => ['required', 'distinct', 'regex:/^[a-z0-9][a-z0-9.+-]{0,79}$/D'],
            $prefix.'zabbix.enabled' => 'required|boolean', $prefix.'zabbix.server' => ['nullable', 'string', 'max:500', 'regex:/^[A-Za-z0-9_.:,\/\[\]-]+$/D'],
            $prefix.'zabbix.activeServer' => ['nullable', 'string', 'max:500', 'regex:/^[A-Za-z0-9_.:,\[\]-]+$/D'],
            $prefix.'zabbix.hostname' => ['nullable', 'regex:/^[A-Za-z0-9_.-]{1,128}$/D'],
            $prefix.'zabbix.psk' => ['nullable', 'regex:/^(?:[a-fA-F0-9]{2}){16,256}$/D'],
            $prefix.'zabbix.pskIdentity' => ['nullable', 'regex:/^[A-Za-z0-9_.:-]{1,128}$/D']];
    }
}
