<?php

namespace App\Services;

use App\Models\Setting;

class Branding
{
    public static function current(): array
    {
        $stored = Setting::current()['branding'] ?? [];
        $data = ['primaryColor' => '#85dfc4', 'accentColor' => '#93decf', 'logoFile' => null, 'backgroundFile' => null];
        foreach (['primaryColor', 'accentColor'] as $key) {
            if (preg_match('/^#[0-9a-fA-F]{6}$/D', $stored[$key] ?? '')) {
                $data[$key] = $stored[$key];
            }
        }
        foreach (['logoFile', 'backgroundFile'] as $key) {
            if (preg_match('/^[a-f0-9]{64}\.(png|jpg|webp)$/D', $stored[$key] ?? '')) {
                $data[$key] = $stored[$key];
            }
        }

        return $data;
    }

    public static function publicSettings(): array
    {
        $data = self::current();

        return ['primaryColor' => $data['primaryColor'], 'accentColor' => $data['accentColor'],
            'logoUrl' => $data['logoFile'] ? url('/branding/media/'.$data['logoFile']) : null,
            'backgroundUrl' => $data['backgroundFile'] ? url('/branding/media/'.$data['backgroundFile']) : asset('images/observatory.png'),
            'customBackground' => (bool) $data['backgroundFile'],
            'faviconUrl' => $data['logoFile'] ? url('/branding/media/'.$data['logoFile']) : asset('favicon.svg'),
            'primaryText' => self::foreground($data['primaryColor'])];
    }

    public static function directory(): string
    {
        return config('olympra.branding_directory');
    }

    public static function pgAdminOrigin(): string
    {
        $url = (Setting::current()['publicUrl'] ?? '') ?: config('app.url');
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        if (($parts['scheme'] ?? '') !== 'https' || ! preg_match('/\A[a-z0-9.-]+\z/i', $host)) {
            return '';
        }

        return 'https://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private static function foreground(string $color): string
    {
        $rgb = array_map(fn ($value) => hexdec($value) / 255, str_split(substr($color, 1), 2));
        $linear = array_map(fn ($value) => $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4, $rgb);
        $light = $linear[0] * 0.2126 + $linear[1] * 0.7152 + $linear[2] * 0.0722;

        return $light > 0.179 ? '#08121b' : '#ffffff';
    }
}
