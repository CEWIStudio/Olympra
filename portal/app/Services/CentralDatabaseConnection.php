<?php

namespace App\Services;

use PDO;
use Pdo\Mysql;

class CentralDatabaseConnection
{
    public function connect(array $config): PDO
    {
        $host = $config['host'];
        $port = (int) $config['port'];
        $ca = '/etc/ssl/certs/ca-certificates.crt';
        abort_unless(is_file($ca), 503, 'Het vertrouwde CA-bundle ontbreekt.');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => false];
        if ($config['engine'] === 'mysql') {
            $options[Mysql::ATTR_SSL_CA] = $ca;
            $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
            $pdo = new PDO('mysql:host='.$host.';port='.$port.';charset=utf8mb4', $config['username'], $config['password'], $options);
            abort_unless((string) $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchColumn(1) !== '', 502, 'De centrale databaseverbinding is niet versleuteld.');
        } else {
            $pdo = new PDO('pgsql:host='.$host.';port='.$port.';dbname='.$config['adminDatabase'].';sslmode=verify-full;sslrootcert='.$ca.';connect_timeout=5', $config['username'], $config['password'], $options);
        }

        return $pdo;
    }
}
