<?php

namespace App\Services;

use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class CentralDatabase
{
    public function settings(): array
    {
        return array_replace(['enabled' => false, 'engine' => 'mysql', 'host' => '', 'port' => 3306, 'username' => '', 'password' => '', 'adminDatabase' => 'postgres'], Setting::current()['centralDatabase'] ?? []);
    }

    public function fingerprint(array $settings): string
    {
        $identity = [];
        foreach (['engine', 'host', 'port', 'username', 'password', 'adminDatabase'] as $key) {
            $identity[$key] = (string) ($settings[$key] ?? '');
        }

        return hash_hmac('sha256', json_encode($identity, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function active(): array
    {
        $settings = $this->settings();
        abort_unless($settings['enabled'] && ($settings['verified'] ?? '') === $this->fingerprint($settings), 422, 'Test en activeer eerst de centrale databasekoppeling.');

        return $settings;
    }

    public static function validPostgresName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $name) === 1 && ! str_starts_with($name, 'pg_');
    }

    public function postgresName(array $settings, string $slug, string $environment): string
    {
        abort_unless(in_array($environment, ['test', 'acceptatie', 'productie'], true)
            && preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $slug), 422, 'Ongeldige stacknaam of omgeving.');
        $name = str_replace('-', '_', $slug).'_'.$environment;
        if (str_starts_with($name, 'pg_')) {
            $name = 'app_'.$name;
        }
        $reserved = Application::where('engine', 'coolify')->lazyById()->contains(
            fn (Application $stack): bool => ($stack->provider_data['centralDatabase']['database'] ?? null) === $name
        );
        $query = app(CentralDatabaseConnection::class)->connect($settings)
            ->prepare('SELECT datname FROM pg_database WHERE datname = ?');
        $query->execute([$name]);

        return $reserved || $query->fetchColumn() !== false ? $name.'_'.bin2hex(random_bytes(4)) : $name;
    }

    public function provision(Application $app): void
    {
        $data = $app->fresh()->provider_data;
        if (($data['databaseMode'] ?? '') !== 'central') {
            return;
        }
        $plan = $data['centralDatabase'];
        if (($plan['state'] ?? '') === 'ready') {
            return;
        }
        abort_unless(($plan['state'] ?? '') === 'pending', 409, 'De centrale databaseaanmaak is niet bevestigd. Controleer de database; geen automatische herhaling of verwijdering.');
        $settings = $this->active();
        abort_unless(hash_equals($plan['fingerprint'], $this->fingerprint($settings)), 409, 'De centrale koppeling is na de stackaanvraag gewijzigd.');
        abort_unless(preg_match('/^op_[a-f0-9]{20}$/D', $plan['username'])
            && ($settings['engine'] === 'pgsql' ? self::validPostgresName($plan['database'])
                : preg_match('/^op_[a-f0-9]{20}$/D', $plan['database'])), 422, 'Ongeldig beheerd database-ID.');
        $password = $data['environment']['DB_PASSWORD'];
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $password), 422);
        $this->state($app, 'creating', 'pending');
        try {
            $pdo = app(CentralDatabaseConnection::class)->connect($settings);
            $db = $plan['database'];
            $user = $plan['username'];
            $quotedPassword = $pdo->quote($password);
            abort_unless(is_string($quotedPassword), 502);
            if ($settings['engine'] === 'mysql') {
                $pdo->exec('CREATE DATABASE `'.$db.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $pdo->exec("CREATE USER '".$user."'@'%' IDENTIFIED BY ".$quotedPassword.' REQUIRE SSL');
                $pdo->exec('GRANT ALL PRIVILEGES ON `'.$db."`.* TO '".$user."'@'%'");
            } else {
                $pdo->exec('CREATE ROLE "'.$user.'" LOGIN PASSWORD '.$quotedPassword.' NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION');
                $pdo->exec('CREATE DATABASE "'.$db.'" OWNER "'.$user.'"');
                $pdo->exec('REVOKE ALL ON DATABASE "'.$db.'" FROM PUBLIC');
            }
            $this->state($app, 'ready');
            AuditEvent::record('system:database', 'stack.database.created', $app->id);
        } catch (\Throwable) {
            $this->state($app, 'failed');
            abort(502, 'Centrale databaseaanmaak niet bevestigd. Eventueel gedeeltelijk aangemaakte resources blijven behouden. Laat een databasebeheerder dit controleren; er volgt geen automatische herhaling.');
        }
    }

    private function state(Application $app, string $state, ?string $expected = null): void
    {
        DB::transaction(function () use ($app, $state, $expected): void {
            $current = Application::query()->lockForUpdate()->findOrFail($app->id);
            $data = $current->provider_data;
            abort_if($expected !== null && ($data['centralDatabase']['state'] ?? null) !== $expected, 409, 'Databaseaanmaak is al gestart.');
            $data['centralDatabase']['state'] = $state;
            $current->update(['provider_data' => $data]);
            $app->refresh();
        });
    }
}
