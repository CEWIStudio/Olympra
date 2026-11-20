<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;

class ConfigureCoolify extends Command
{
    protected $signature = 'olympra:coolify-configure {--token-file=}';

    protected $description = 'Import the private local Coolify integration token';

    public function handle(): int
    {
        $file = $this->option('token-file');
        if (! is_string($file) || ! is_file($file) || is_link($file) || filesize($file) > 8192) {
            $this->error('Ongeldig lokaal tokenbestand.');

            return self::FAILURE;
        }
        $data = json_decode(file_get_contents($file), true);
        if (! is_array($data) || ! preg_match('/^[0-9]+\|[A-Za-z0-9]{20,200}$/D', $data['token'] ?? '') || ! preg_match('/^[a-f0-9]{64}$/D', $data['installation'] ?? '')) {
            $this->error('Ongeldige Coolify-bootstrapgegevens.');

            return self::FAILURE;
        }
        $settings = Setting::current();
        $old = $settings['coolify'] ?? [];
        if (isset($old['installation']) && $old['installation'] !== $data['installation']) {
            $this->error('Andere Coolify-installatie gevonden; geen automatische resourceovername.');

            return self::FAILURE;
        }
        Setting::saveCurrent([...$settings, 'coolify' => [...$old, 'enabled' => $old['enabled'] ?? true, ...$data]]);
        $this->info('Lokale Coolify-koppeling opgeslagen; token blijft versleuteld.');

        return self::SUCCESS;
    }
}
