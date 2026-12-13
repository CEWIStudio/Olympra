<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

final class AccessPolicy
{
    public static function settings(): array
    {
        return Setting::find(2)?->value ?? [];
    }

    public static function active(): bool
    {
        return (self::settings()['enforce'] ?? false) === true;
    }

    public static function valid(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && IpUtils::checkIp($ip, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
    }

    public static function local(Request $request): bool
    {
        $ip = (string) $request->headers->get('X-Olympra-Local');
        $policy = self::settings();

        return isset($policy['proofHash'])
            && hash_equals($policy['proofHash'], hash('sha256', (string) $request->headers->get('X-Olympra-Proof')))
            && self::valid($ip) && $ip === ($policy['address'] ?? null)
            && $request->headers->get('host') === ($policy['host'] ?? '')
            && $request->isSecure();
    }
}
