<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use ZipArchive;

class PlaybookSource
{
    public static function defaults(): array
    {
        return ['source' => 'bundled', 'projectId' => null, 'ref' => 'main', 'token' => '',
            'accessPlaybook' => 'managed-access.yml', 'softwarePlaybook' => 'managed-software.yml', 'updatePlaybook' => 'update.yml',
            'defaults' => ['packages' => ['curl', 'htop', 'unzip'], 'zabbix' => ['enabled' => false, 'server' => '', 'activeServer' => '', 'hostname' => '', 'psk' => '', 'pskIdentity' => 'olympra']]];
    }

    public function settings(): array
    {
        $stored = Setting::current()['ansible'] ?? [];
        $settings = array_replace(self::defaults(), $stored);
        $settings['defaults'] = array_replace(self::defaults()['defaults'], $stored['defaults'] ?? []);
        $settings['defaults']['zabbix'] = array_replace(self::defaults()['defaults']['zabbix'], $stored['defaults']['zabbix'] ?? [], Setting::current()['zabbix'] ?? []);

        return $settings;
    }

    public function snapshot(string $action): array
    {
        abort_unless(in_array($action, ['prepare', 'access', 'software', 'update'], true), 422);
        if ($action === 'prepare') {
            return ['source' => 'bundled', 'commit' => 'bundled-0.12.0', 'playbook' => 'connection.yml'];
        }
        $config = $this->settings();
        $playbook = $config[$action.'Playbook'];
        if ($config['source'] === 'bundled') {
            return ['source' => 'bundled', 'commit' => 'bundled-0.12.0', 'playbook' => $playbook];
        }
        $url = rtrim(Setting::current()['gitlabUrl'] ?? '', '/');
        abort_unless($url && $config['projectId'] && $config['token'], 422, 'Stel GitLab-server, Ansible-project en read_api/read_repository-token in.');
        $response = Http::withHeaders(['PRIVATE-TOKEN' => $config['token']])->timeout(25)->withoutRedirecting()
            ->get($url.'/api/v4/projects/'.(int) $config['projectId'].'/repository/commits/'.rawurlencode($config['ref']));
        abort_unless($response->successful() && preg_match('/^[a-f0-9]{40,64}$/D', $response->json('id') ?? ''), 502, 'GitLab-playbookcommit kon niet worden opgehaald. Controleer project, branch, certificaat en token.');

        return ['source' => 'gitlab', 'commit' => $response->json('id'), 'projectId' => (int) $config['projectId'],
            'origin' => hash('sha256', $url), 'ref' => $config['ref'], 'playbook' => $playbook];
    }

    public function assertCompatible(array $source): void
    {
        if (($source['source'] ?? '') === 'bundled') {
            abort_unless(($source['commit'] ?? '') === 'bundled-0.12.0', 409, 'Het uitvoeringspakket is bijgewerkt. Start een nieuwe taak met het huidige pakket.');

            return;
        }
        $config = $this->settings();
        $url = rtrim(Setting::current()['gitlabUrl'] ?? '', '/');
        abort_unless($config['source'] === 'gitlab' && ($source['origin'] ?? '') === hash('sha256', $url) && (int) $config['projectId'] === ($source['projectId'] ?? null), 409, 'De GitLab-playbookbron is gewijzigd. Start een nieuwe taak.');
    }

    public function materialize(array $source, string $directory): string
    {
        $this->assertCompatible($source);
        if ($source['source'] === 'bundled') {
            $root = config('olympra.ansible_directory');
        } else {
            $config = $this->settings();
            $url = rtrim(Setting::current()['gitlabUrl'] ?? '', '/');
            abort_unless($config['source'] === 'gitlab' && $source['origin'] === hash('sha256', $url) && (int) $config['projectId'] === $source['projectId'], 409, 'De GitLab-playbookbron is gewijzigd. Start een nieuwe taak.');
            $archive = $directory.'/repository.zip';
            try {
                $response = Http::withHeaders(['PRIVATE-TOKEN' => $config['token']])->timeout(60)->withoutRedirecting()
                    ->withOptions(['sink' => $archive, 'progress' => function ($total, $downloaded): void {
                        abort_if($total > 52428800 || $downloaded > 52428800, 422, 'Playbookarchief is te groot.');
                    }])->get($url.'/api/v4/projects/'.$source['projectId'].'/repository/archive.zip', ['sha' => $source['commit']]);
                abort_unless($response->successful(), 502, 'Het vastgelegde GitLab-playbookarchief kon niet worden gedownload.');
                $root = $this->extract($archive, $directory.'/repository');
            } finally {
                if (is_file($archive)) {
                    unlink($archive);
                }
            }
        }
        $playbook = $source['playbook'];
        abort_unless(is_string($playbook) && preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.\/-]*\.ya?ml$/D', $playbook) && ! in_array('..', explode('/', $playbook), true), 422, 'Ongeldig playbookpad.');
        $path = $root.'/'.$playbook;
        abort_unless(is_file($path) && ! is_link($path) && str_starts_with(realpath($path), realpath($root).DIRECTORY_SEPARATOR), 422, 'Het gekozen playbook ontbreekt in de vastgelegde bron.');

        return $path;
    }

    public function extract(string $archive, string $destination): string
    {
        $zip = new ZipArchive;
        abort_unless($zip->open($archive) === true, 422, 'GitLab gaf geen geldig ZIP-archief.');
        try {
            abort_if($zip->numFiles > 5000, 422, 'Te veel bestanden in het playbookproject.');
            $total = 0;
            $entries = [];
            $prefix = null;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $name = $stat['name'];
                $parts = explode('/', rtrim($name, '/'));
                abort_if(str_contains($name, '\\') || str_contains($name, ':') || preg_match('/[\x00-\x1f]/', $name) || str_starts_with($name, '/') || in_array('..', $parts, true) || in_array('.', $parts, true) || in_array('', $parts, true), 422, 'Onveilig pad in het GitLab-archief.');
                $prefix ??= $parts[0];
                abort_unless($parts[0] === $prefix && ! isset($entries[$name]), 422, 'Onverwachte archiefstructuur.');
                $zip->getExternalAttributesIndex($index, $system, $attributes);
                abort_if((($attributes >> 16) & 0170000) === 0120000, 422, 'Symlinks zijn niet toegestaan in playbookarchieven.');
                $total += $stat['size'];
                abort_if($stat['size'] > 10485760 || $total > 52428800, 422, 'Playbookproject is te groot.');
                $entries[$name] = $index;
            }
            abort_unless($prefix, 422, 'Leeg playbookarchief.');
            mkdir($destination, 0700);
            foreach ($entries as $name => $index) {
                $path = $destination.'/'.$name;
                if (str_ends_with($name, '/')) {
                    if (! is_dir($path)) {
                        mkdir($path, 0700, true);
                    }

                    continue;
                }
                if (! is_dir(dirname($path))) {
                    mkdir(dirname($path), 0700, true);
                }
                abort_if(file_put_contents($path, $zip->getFromIndex($index)) === false, 503, 'Playbookbestand opslaan mislukt.');
                chmod($path, 0600);
            }

            return $destination.'/'.$prefix;
        } finally {
            $zip->close();
        }
    }
}
