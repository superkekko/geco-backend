<?php
declare(strict_types=1);

/**
 * Applica le migrazioni del database mancanti (sql/migrations/).
 *
 *   php bin/migrate.php            applica quelle mancanti
 *   php bin/migrate.php --status   elenca applicate e mancanti senza modificare nulla
 *
 * Normalmente non serve: le migrazioni partono da sole al primo accesso dopo
 * l'aggiornamento (salvo AUTO_MIGRATE=0 nel .env). Utile nei deploy e in CI.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';
\Geco\Support\Env::load(__DIR__ . '/../.env');

$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s',
    $_ENV['DB_HOST'] ?? '127.0.0.1', (int) ($_ENV['DB_PORT'] ?? 3306), $_ENV['DB_NAME'] ?? 'geco');
$db = new MeekroDB($dsn, $_ENV['DB_USER'] ?? 'geco', $_ENV['DB_PASSWORD'] ?? '');
$migrator = new \Geco\Support\Migrator($db, __DIR__ . '/../sql/migrations');

if (in_array('--status', $argv, true)) {
    $applied = $migrator->applied();
    foreach ($migrator->available() as $name) {
        echo (in_array($name, $applied, true) ? '[x] ' : '[ ] ') . $name . PHP_EOL;
    }
    exit(0);
}

try {
    $done = $migrator->run();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Migrazione fallita: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
echo $done === [] ? "Database già aggiornato.\n" : "Applicate:\n  " . implode("\n  ", $done) . "\n";
