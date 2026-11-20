<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class PersonalSshKeys
{
    public function path(string $id): string
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $id), 500);

        return config('olympra.pending_ssh_directory').DIRECTORY_SEPARATOR.$id;
    }

    public function assignUsername(User $user, ?string $name, bool $persist = true): void
    {
        if (! $name && ! $user->ssh_username) {
            $parts = preg_split('/[^a-z]+/', strtolower(Str::ascii($user->name)), -1, PREG_SPLIT_NO_EMPTY);
            $base = $parts ? (count($parts) === 1 ? substr($parts[0], 0, 3) : substr($parts[0], 0, 1).substr($parts[array_key_last($parts)], 0, 2)) : 'usr';
            for ($suffix = 1; $suffix <= 100000; $suffix++) {
                $candidate = $base.($suffix === 1 ? '' : $suffix);
                if ($this->reserved($candidate) || User::where('ssh_username', $candidate)->where('id', '!=', $user->id)->exists()) {
                    continue;
                }
                DB::table('ssh_account_names')->insertOrIgnore(['name' => $candidate, 'user_id' => $user->id]);
                if ((int) DB::table('ssh_account_names')->where('name', $candidate)->value('user_id') === $user->id) {
                    $name = $candidate;
                    break;
                }
            }
            abort_unless($name, 422, 'Geen vrije SSH-accountnaam beschikbaar.');
        }
        $name = $name ?: $user->ssh_username;
        abort_unless(preg_match('/^[a-z_][a-z0-9_-]{0,30}$/D', $name), 422, 'Gebruik een lowercase Linux-naam van maximaal 31 tekens (letters, cijfers, _ en -).');
        abort_if($this->reserved($name), 422, 'Deze systeemnaam is gereserveerd.');
        abort_if(preg_match('/^opuser[0-9]+$/D', $name) && $name !== 'opuser'.$user->id, 422, 'De automatische opuser-naam hoort bij een andere gebruiker.');
        $existing = DB::table('ssh_account_names')->where('name', $name)->first();
        abort_if($existing && (int) $existing->user_id !== $user->id, 422, 'Deze SSH-naam is al gebruikt door een andere gebruiker en kan niet worden overgenomen.');
        abort_if(User::where('ssh_username', $name)->where('id', '!=', $user->id)->exists(), 422, 'Deze SSH-naam is al in gebruik.');
        DB::table('ssh_account_names')->insertOrIgnore(['name' => $name, 'user_id' => $user->id]);
        abort_unless((int) DB::table('ssh_account_names')->where('name', $name)->value('user_id') === $user->id, 422, 'Deze SSH-naam is al in gebruik.');
        $user->forceFill(['ssh_username' => $name]);
        if ($persist) {
            $user->save();
        }
    }

    public function generate(User $user): void
    {
        $this->assignUsername($user, $user->ssh_username, false);
        abort_if($user->ssh_public_key, 409, 'Deze gebruiker heeft al een sleutel.');
        $directory = config('olympra.pending_ssh_directory');
        abort_unless(is_dir($directory) && is_writable($directory), 503, 'De tijdelijke sleutelopslag is niet beschikbaar.');
        $id = bin2hex(random_bytes(32));
        $temporary = $directory.DIRECTORY_SEPARATOR.'generate-'.$id;
        abort_unless(mkdir($temporary, 0700), 503, 'Tijdelijke sleutelmap maken is mislukt.');
        $file = $temporary.DIRECTORY_SEPARATOR.'key';
        try {
            $process = new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'olympra-user-'.$user->id, '-f', $file]);
            $process->setTimeout(15)->run();
            abort_unless($process->isSuccessful(), 503, 'SSH-sleutel genereren is mislukt.');
            $public = trim(file_get_contents($file.'.pub'));
            $fingerprint = new Process(['ssh-keygen', '-l', '-E', 'sha256', '-f', $file.'.pub']);
            $fingerprint->setTimeout(10)->run();
            abort_unless($fingerprint->isSuccessful() && preg_match('/SHA256:[A-Za-z0-9+\/]+/', $fingerprint->getOutput(), $match), 503, 'Sleutelcontrole mislukt.');
            abort_if(file_put_contents($this->path($id), Crypt::encryptString(file_get_contents($file)), LOCK_EX) === false, 503, 'Sleutel veilig opslaan is mislukt.');
            chmod($this->path($id), 0600);
            $user->forceFill(['ssh_username' => $user->ssh_username, 'ssh_public_key' => $public,
                'ssh_fingerprint' => $match[0], 'ssh_download_id' => $id, 'ssh_download_expires_at' => now()->addDays(7)])->save();
        } catch (\Throwable $error) {
            if (is_file($this->path($id))) {
                unlink($this->path($id));
            }
            throw $error;
        } finally {
            foreach ([$file, $file.'.pub'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($temporary);
        }
    }

    private function reserved(string $name): bool
    {
        return str_starts_with($name, 'olympra') || in_array($name, ['root', 'daemon', 'bin', 'sys', 'sync', 'games', 'man', 'lp', 'mail', 'news', 'uucp', 'proxy', 'www-data', 'backup', 'list', 'irc', 'gnats', 'nobody', '_apt', 'sshd', 'systemd-network', 'systemd-timesync', 'messagebus'], true);
    }

    public function status(User $user): array
    {
        return ['username' => $user->ssh_username, 'publicKey' => $user->ssh_public_key, 'fingerprint' => $user->ssh_fingerprint,
            'downloadAvailable' => (bool) ($user->ssh_download_id && $user->ssh_download_expires_at?->isFuture() && is_file($this->path($user->ssh_download_id))),
            'expiresAt' => $user->ssh_download_expires_at?->toIso8601String()];
    }

    public function consume(User $user, string $password): string
    {
        abort_unless($user->is_active && $user->local_login_enabled && Hash::check($password, $user->password), 422, 'Bevestig met je eigen lokale wachtwoord.');

        return Cache::lock('ssh-download:'.$user->id, 30)->block(5, function () use ($user, $password): string {
            $user->refresh();
            abort_unless($user->is_active && $user->local_login_enabled && Hash::check($password, $user->password), 403);
            abort_unless($this->status($user)['downloadAvailable'], 410, 'De sleutel is al gedownload, verlopen of door een herstart gewist.');
            $path = $this->path($user->ssh_download_id);
            $private = Crypt::decryptString(file_get_contents($path));
            abort_unless(unlink($path), 503, 'Sleutel kon niet veilig worden vrijgegeven.');
            $user->forceFill(['ssh_download_id' => null, 'ssh_download_expires_at' => null])->save();

            return $private;
        });
    }

    public function prune(): void
    {
        $directory = config('olympra.pending_ssh_directory');
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (preg_match('/^generate-[a-f0-9]{64}$/D', basename($path)) && is_dir($path) && ! is_link($path) && filemtime($path) < now()->subMinutes(15)->timestamp) {
                foreach (['key', 'key.pub'] as $name) {
                    if (is_file($path.DIRECTORY_SEPARATOR.$name)) {
                        unlink($path.DIRECTORY_SEPARATOR.$name);
                    }
                }
                rmdir($path);
            }
            if (preg_match('/^[a-f0-9]{64}$/D', basename($path)) && is_file($path) && ! is_link($path) && filemtime($path) < now()->subDays(7)->timestamp) {
                unlink($path);
            }
        }
    }

    public function accounts(array $grants): array
    {
        return collect($grants)->map(function (array $grant): array {
            $user = User::findOrFail($grant['userId']);
            abort_unless($user->is_active && $user->ssh_public_key && $user->ssh_username, 422, 'Een geselecteerde gebruiker is uitgeschakeld of mist een SSH-sleutel.');

            return ['name' => $user->ssh_username, 'publicKeys' => [$user->ssh_public_key], 'sudo' => (bool) $grant['sudo'], 'managedId' => (string) $user->id];
        })->all();
    }
}
