<?php

return [
    'web' => ['name' => 'Webapplicatie', 'description' => 'Eigen HTTP-Dockerfile; zonder database.', 'database' => null, 'redis' => false, 'port' => 8080],
    'laravel' => ['name' => 'Laravel · MariaDB en Redis', 'description' => 'Eigen Laravel HTTP-Dockerfile, database en cache binnen dezelfde stack.', 'database' => 'mysql', 'redis' => true, 'port' => 8080],
    'node' => ['name' => 'Node.js · PostgreSQL en Redis', 'description' => 'Eigen Node.js HTTP-Dockerfile met PostgreSQL en Redis.', 'database' => 'pgsql', 'redis' => true, 'port' => 3000],
    'python' => ['name' => 'Python · PostgreSQL', 'description' => 'Eigen Python HTTP-Dockerfile met PostgreSQL.', 'database' => 'pgsql', 'redis' => false, 'port' => 8000],
];
