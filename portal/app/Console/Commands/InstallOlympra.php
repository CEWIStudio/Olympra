<?php

namespace App\Console\Commands;

use App\Jobs\RunDeployment;
use App\Models\Deployment;
use App\Models\LocalGroup;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Services\Target;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class InstallOlympra extends Command
{
    protected $signature = 'olympra:install {--credentials-file= : Sla nieuwe noodcredentials atomair op voor hervatten} {--verify-target : Controleer SSH en de rootless Docker-helper op de lokale server}';

    protected $description = 'Initialiseer de lokale beheerder en testserver zonder bestaande instellingen te overschrijven';

    public function handle(): int
    {
        $credentialsPath = $this->option('credentials-file') ?: null;
        $password = null;
        $user = DB::transaction(function () use ($credentialsPath, &$password): User {
            $user = User::where('subject', 'local:breakglass')->first();
            if ($user) {
                if ($credentialsPath) {
                    $content = is_file($credentialsPath) && ! is_link($credentialsPath) ? file_get_contents($credentialsPath) : '';
                    preg_match('/^Wachtwoord: (\S+)$/m', $content, $match);
                    if (! isset($match[1]) || ! Hash::check($match[1], $user->password)) {
                        throw new \RuntimeException('Noodaccount bestaat, maar passende bewaarde credentials ontbreken. Het wachtwoord wordt niet automatisch gereset.');
                    }
                }

                return $user;
            }
            $password = Str::random(40);
            if ($credentialsPath) {
                if (is_link($credentialsPath) || ! is_dir(dirname($credentialsPath)) || ! is_writable(dirname($credentialsPath))) {
                    throw new \RuntimeException('Credentialsmap ontbreekt, is niet schrijfbaar of bevat een symlink.');
                }
                File::replace($credentialsPath, "Noodaccount: breakglass@olympra.local\nWachtwoord: ".$password."\n", 0600);
            }

            return User::create(['subject' => 'local:breakglass', 'name' => 'Noodbeheerder', 'email' => 'breakglass@olympra.local',
                'password' => $password, 'role' => 'admin', 'groups' => []]);
        });
        if ($password && ! $credentialsPath) {
            $this->line('Noodaccount: breakglass@olympra.local');
            $this->line('Wachtwoord: '.$password);
        }
        Setting::saveCurrent(Setting::current());
        $server = ManagedServer::firstOrCreate(['host' => 'host.docker.internal'], ['name' => 'Lokale deployomgeving — rootless Docker', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'groups' => ['olympra-operators', 'olympra-viewers'], 'subjects' => []]);
        foreach ($server->groups ?? [] as $name) {
            LocalGroup::firstOrCreate(['name' => $name], ['description' => 'Standaard toegangsgroep']);
        }
        if ($server->name === 'Lokale testserver — rootless Docker') {
            $server->update(['name' => 'Lokale deployomgeving — rootless Docker']);
        }
        if ($this->option('verify-target')) {
            $snapshot = app(Target::class)->run($server, ['action' => 'inventory']);
            $server->update(['snapshot' => $snapshot]);
            $this->info('Lokale SSH/rootless-inventariscontrole geslaagd.');
        }
        if (! $server->snapshot && ! Deployment::where('server_id', $server->id)->whereIn('state', ['queued', 'running'])->exists()) {
            $job = Deployment::create(['server_id' => $server->id, 'user_id' => $user->id, 'action' => 'inventory', 'state' => 'queued']);
            RunDeployment::dispatch($job->id);
        }
        $this->info('Olympra geinitialiseerd.');

        return self::SUCCESS;
    }
}
