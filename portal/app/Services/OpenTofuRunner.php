<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\VmProvision;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class OpenTofuRunner
{
    public function connectionKey(): string
    {
        $settings = Setting::current()['proxmox'] ?? [];

        return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
    }

    public function create(VmProvision $row, array $desired): array
    {
        return $this->locked($row, function (string $directory) use ($row, $desired): array {
            abort_if(is_file($directory.'/terraform.tfstate'), 409, 'OpenTofu-state bestaat al. Geen automatische herhaling.');
            $key = $this->connectionKey();
            $summary = $this->planIn($row, $desired, $directory, 'initial.tfplan', true);
            abort_unless(hash_equals($key, $this->connectionKey()), 409, 'Proxmox-koppeling gewijzigd tijdens planning.');
            $this->execute($row, $directory, ['apply', '-input=false', '-no-color', '-lock-timeout=5s', '-parallelism=1', 'initial.tfplan']);
            $this->protect($directory);

            return $summary;
        });
    }

    public function plan(VmProvision $row, array $desired, string $runId): array
    {
        abort_unless(Str::isUuid($runId), 422);

        return $this->locked($row, function (string $directory) use ($row, $desired, $runId): array {
            abort_unless(is_file($directory.'/terraform.tfstate'), 409, 'OpenTofu-state ontbreekt. Herstel de back-up; de VM wordt niet opnieuw aangemaakt.');
            $filename = $runId.'.tfplan';
            $summary = $this->planIn($row, $desired, $directory, $filename, false);

            return ['summary' => $summary, 'hash' => hash_file('sha256', $directory.'/'.$filename)];
        });
    }

    public function apply(VmProvision $row, array $desired, string $runId, string $planHash): void
    {
        abort_unless(Str::isUuid($runId), 422);
        $this->locked($row, function (string $directory) use ($row, $desired, $runId, $planHash): void {
            $connection = $this->connectionKey();
            $file = $directory.'/'.$runId.'.tfplan';
            abort_unless(is_file($directory.'/terraform.tfstate') && is_file($file) && ! is_link($file) && hash_equals($planHash, hash_file('sha256', $file)), 409, 'Het goedgekeurde OpenTofu-plan of de state ontbreekt of is gewijzigd. Maak een nieuw plan.');
            $this->configure($desired, $directory);
            $this->execute($row, $directory, ['init', '-input=false', '-no-color', '-lockfile=readonly']);
            abort_unless(hash_equals($connection, $this->connectionKey()), 409, 'Proxmox-koppeling gewijzigd vóór toepassen. Maak een nieuw plan.');
            $this->execute($row, $directory, ['apply', '-input=false', '-no-color', '-lock-timeout=5s', '-parallelism=1', $runId.'.tfplan']);
            $this->protect($directory);
            unlink($file);
        });
    }

    public function assertOwnership(VmProvision $row): void
    {
        $settings = Setting::current()['proxmox'] ?? [];
        abort_unless(($row->plan['engine'] ?? '') === 'opentofu' && $row->state === 'succeeded' && $row->cluster_key === hash('sha256', $settings['url'] ?? ''), 409, 'Deze VM heeft geen actieve OpenTofu-koppeling in dit cluster.');
        $desired = $row->plan['infrastructure'];
        $api = new Proxmox($settings);
        $guest = collect($api->resources())->first(fn ($item) => ($item['type'] ?? '') === 'qemu' && (int) ($item['vmid'] ?? 0) === $row->vmid);
        abort_unless($guest && empty($guest['template']) && ($guest['node'] ?? '') === $desired['node'] && ($guest['name'] ?? '') === $desired['name'], 409, 'De VM ontbreekt of naam/node is buiten Olympra gewijzigd.');
        $config = $api->request('GET', '/nodes/'.rawurlencode($desired['node']).'/qemu/'.$row->vmid.'/config');
        abort_unless(preg_match('/(?:^|,)uuid='.preg_quote($desired['uuid'], '/').'(?:,|$)/i', $config['smbios1'] ?? ''), 409, 'VM-identiteit komt niet overeen met de oorspronkelijke OpenTofu-uitrol.');
    }

    private function planIn(VmProvision $row, array $desired, string $directory, string $filename, bool $creating): array
    {
        $this->configure($desired, $directory);
        $this->execute($row, $directory, ['init', '-input=false', '-no-color', '-lockfile=readonly']);
        $this->execute($row, $directory, ['validate', '-no-color']);
        $this->execute($row, $directory, ['plan', '-input=false', '-no-color', '-lock-timeout=5s', '-parallelism=1', '-out='.$filename]);
        $this->protect($directory);
        $json = $this->execute($row, $directory, ['show', '-json', $filename]);
        $plan = json_decode($json, true, 128, JSON_THROW_ON_ERROR);

        return app(OpenTofuConfiguration::class)->summary($plan, $creating);
    }

    private function configure(array $desired, string $directory): void
    {
        $this->write($directory.'/main.tf.json', json_encode(app(OpenTofuConfiguration::class)->document($desired), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        $this->write($directory.'/.terraform.lock.hcl', file_get_contents(resource_path('opentofu/provider.lock.hcl')));
        $mirror = str_replace('\\', '/', config('olympra.tofu_provider_directory'));
        $this->write($directory.'/tofu.rc', "disable_checkpoint = true\nprovider_installation {\n filesystem_mirror {\n path = ".json_encode($mirror, JSON_UNESCAPED_SLASHES)."\n include = [\"registry.opentofu.org/bpg/proxmox\"]\n }\n}\n");
    }

    private function execute(VmProvision $row, string $directory, array $arguments): string
    {
        $settings = Setting::current()['proxmox'] ?? [];
        abort_unless($row->cluster_key === hash('sha256', $settings['url'] ?? '') && ! empty($settings['tokenId']) && ! empty($settings['tokenSecret']), 409, 'Proxmox-koppeling ontbreekt of is gewijzigd.');
        $url = parse_url($settings['url'] ?? '');
        abort_unless(is_array($url) && ($url['scheme'] ?? '') === 'https' && ! isset($url['user']) && ! isset($url['pass']) && ! isset($url['query']) && ! isset($url['fragment']) && in_array($url['path'] ?? '', ['', '/'], true), 422, 'OpenTofu vereist een rechtstreekse HTTPS Proxmox-URL zonder pad.');
        $environment = [];
        foreach (array_keys(getenv()) as $name) {
            if (str_starts_with($name, 'TF_') || str_starts_with($name, 'TOFU_') || str_starts_with($name, 'PROXMOX_') || in_array($name, ['SSL_CERT_FILE', 'SSL_CERT_DIR'], true)) {
                $environment[$name] = false;
            }
        }
        $passphrase = base64_encode(hash_hkdf('sha256', config('app.key'), 32, 'olympra-opentofu-state-v1', $row->id));
        $environment = [...$environment, 'TF_IN_AUTOMATION' => '1', 'TF_INPUT' => '0', 'TF_CLI_CONFIG_FILE' => $directory.'/tofu.rc',
            'TF_DATA_DIR' => $directory.'/.terraform', 'CHECKPOINT_DISABLE' => '1',
            'PROXMOX_VE_ENDPOINT' => rtrim($settings['url'], '/').'/', 'PROXMOX_VE_API_TOKEN' => $settings['tokenId'].'='.$settings['tokenSecret'],
            'PROXMOX_VE_INSECURE' => 'false',
            'TF_ENCRYPTION' => 'key_provider "pbkdf2" "olympra" { passphrase = "'.$passphrase.'" }'."\n".'method "aes_gcm" "olympra" { keys = key_provider.pbkdf2.olympra }'."\nstate {\n method = method.aes_gcm.olympra\n enforced = true\n}\nplan {\n method = method.aes_gcm.olympra\n enforced = true\n}\n"];
        if (! empty($settings['caFile'])) {
            abort_unless(preg_match('/^[a-f0-9]{64}\.pem$/D', $settings['caFile']), 422, 'Ongeldige Proxmox-CA.');
            $ca = config('olympra.proxmox_ca_directory').'/'.$settings['caFile'];
            abort_unless(is_file($ca) && ! is_link($ca), 422, 'Proxmox-CA ontbreekt.');
            $environment['SSL_CERT_FILE'] = $ca;
        }
        $bytes = 0;
        $timeout = match ($arguments[0]) {
            'apply' => 720, 'plan' => 240, 'init' => 90, default => 60
        };
        $result = Process::path($directory)->env($environment)->timeout($timeout)->run([config('olympra.tofu_binary'), ...$arguments], function ($type, $output) use (&$bytes): void {
            $bytes += strlen($output);
            abort_if($bytes > 4194304, 502, 'OpenTofu gaf te veel uitvoer.');
        });
        abort_unless($result->successful(), 502, 'OpenTofu '.$arguments[0].' mislukt. Controleer bereikbaarheid, API-rechten, template en eventuele Proxmox-taken. De VM en state blijven behouden; er is geen automatische herhaling.');

        return $result->output();
    }

    private function locked(VmProvision $row, callable $callback): mixed
    {
        abort_unless(Str::isUuid($row->id), 422);
        $root = config('olympra.tofu_directory');
        abort_if(is_link($root), 503, 'Ongeldige OpenTofu-opslag.');
        if (! is_dir($root)) {
            abort_unless(mkdir($root, 0700, true), 503, 'OpenTofu-opslag maken mislukt.');
        }
        $directory = $root.'/'.$row->id;
        abort_if(is_link($directory), 503, 'Ongeldige OpenTofu-werkmap.');
        if (! is_dir($directory)) {
            abort_unless(mkdir($directory, 0700), 503, 'OpenTofu-werkmap maken mislukt.');
        }
        foreach (glob($directory.'/*') ?: [] as $file) {
            abort_if(is_link($file), 503, 'Onverwachte symbolische link in OpenTofu-opslag.');
        }
        $lock = fopen($directory.'/operation.lock', 'c');
        abort_unless($lock && flock($lock, LOCK_EX | LOCK_NB), 409, 'Er loopt al een OpenTofu-actie voor deze VM.');
        try {
            return $callback($directory);
        } finally {
            $this->protect($directory);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function protect(string $directory): void
    {
        chmod($directory, 0700);
        foreach (glob($directory.'/*') ?: [] as $file) {
            if (is_file($file) && ! is_link($file)) {
                chmod($file, 0600);
            }
        }
    }

    private function write(string $path, string $content): void
    {
        abort_if(is_link($path), 503, 'Ongeldig OpenTofu-bestand.');
        abort_if(file_put_contents($path, $content) === false, 503, 'OpenTofu-bestand schrijven mislukt.');
        chmod($path, 0600);
    }
}
