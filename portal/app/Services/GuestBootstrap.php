<?php

namespace App\Services;

class GuestBootstrap
{
    public function publicKey(): string
    {
        $value = trim(file_get_contents(config('olympra.ssh_directory').'/id_ed25519.pub'));
        abort_unless(preg_match('/^ssh-ed25519 [A-Za-z0-9+\/=]+(?: [^\r\n]*)?$/D', $value), 500, 'Olympra SSH-public key ontbreekt of is ongeldig.');

        return $value;
    }

    public function automationScript(): string
    {
        $path = config('olympra.ssh_directory').'/ansible_ed25519.pub';
        abort_unless(is_file($path), 503, 'De aparte Ansible-beheersleutel ontbreekt. Voer de installer-upgrade uit.');
        $key = trim(file_get_contents($path));
        abort_unless(preg_match('/^ssh-ed25519 [A-Za-z0-9+\/=]+(?: [^\r\n]*)?$/D', $key), 500, 'Ongeldige Ansible-public key.');

        abort_unless(is_file(resource_path('provisioning/automation.sh')), 503, 'De Ansible-bootstrap ontbreekt in het pakket.');

        return "OLYMPRA_AUTOMATION_KEY='".base64_encode($key)."'\n".file_get_contents(resource_path('provisioning/automation.sh'));
    }

    public function script(array $users, ?string $root = null): string
    {
        $values = ['publicKey' => $this->publicKey(), 'users' => $users];
        if ($root !== null) {
            $values['vmRoot'] = app(VmLayout::class)->validate($root);
            $values['layoutHelper'] = base64_encode(file_get_contents(resource_path('provisioning/guest-layout.py')));
        }
        $config = json_encode($values, JSON_THROW_ON_ERROR);
        abort_if(strlen($config) > 24576, 422, 'Te veel SSH-keygegevens.');
        $path = resource_path('provisioning/target.py');
        if (! is_file($path)) {
            $path = base_path('../ops/target.py');
        }
        abort_unless(is_file($path) && is_file(resource_path('provisioning/guest.sh')), 500, 'Provisioningbestanden ontbreken in het pakket.');
        $script = "OLYMPRA_CONFIG='".base64_encode($config)."'\nOLYMPRA_TARGET='".base64_encode(file_get_contents($path))."'\n";
        $script .= file_get_contents(resource_path('provisioning/guest.sh'))."\n".$this->automationScript();
        $script .= "\n".$this->motdScript();
        abort_if(strlen($script) > 65536, 422, 'Gastconfiguratie te groot voor QEMU Guest Agent.');

        return $script;
    }

    private function motdScript(): string
    {
        $directory = is_file(resource_path('provisioning/install-motd.sh')) ? resource_path('provisioning') : base_path('../ops');
        abort_unless(is_file($directory.'/install-motd.sh') && is_file($directory.'/olympra-motd.sh'),
            503, 'De Olympra-welkomsttekst ontbreekt in het pakket.');

        return file_get_contents($directory.'/install-motd.sh')."\ninstall_olympra_motd <<'OLYMPRA_MOTD'\n"
            .rtrim(file_get_contents($directory.'/olympra-motd.sh'), "\r\n")."\nOLYMPRA_MOTD\n";
    }

    public function trustHost(string $address, string $key): void
    {
        abort_unless(filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_RES_RANGE), 502, 'Geen bruikbaar gast-IP ontvangen.');
        $key = trim($key);
        abort_unless(preg_match('/^ssh-ed25519 [A-Za-z0-9+\/=]+(?: [^\r\n]*)?$/D', $key), 502, 'Ongeldige hostkey ontvangen van Guest Agent.');
        $file = fopen(config('olympra.ssh_directory').'/known_hosts', 'c+');
        if (! $file || ! flock($file, LOCK_EX)) {
            throw new \RuntimeException('Kan known_hosts niet bijwerken.');
        }
        try {
            $lines = preg_split('/\r?\n/', stream_get_contents($file));
            $lines = array_filter($lines, fn ($line) => $line !== '' && ! str_starts_with($line, $address.' '));
            $lines[] = $address.' '.$key;
            rewind($file);
            ftruncate($file, 0);
            fwrite($file, implode("\n", $lines)."\n");
            fflush($file);
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }
}
