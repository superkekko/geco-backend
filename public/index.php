<?php
declare(strict_types=1);

use DI\ContainerBuilder;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';

// Carica le variabili d'ambiente dal file .env
\Geco\Support\Env::load(__DIR__ . '/../.env');

// Errori PHP a video solo in sviluppo: in produzione vanno solo nel log
// (le eccezioni dell'app sono comunque gestite da JsonErrorHandler).
$isProduction = ($_ENV['APP_ENV'] ?? 'development') === 'production';
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('display_startup_errors', $isProduction ? '0' : '1');
error_reporting(E_ALL);

// In produzione il segreto JWT deve essere robusto: con un valore debole o di
// default chiunque potrebbe forgiare token validi (anche SuperAdmin).
if ($isProduction) {
    $jwtSecret = (string) ($_ENV['JWT_SECRET'] ?? '');
    if (strlen($jwtSecret) < 32 || in_array($jwtSecret, ['change-me', 'changeme', 'secret'], true)) {
        http_response_code(500);
        header('Content-Type: application/json');
        error_log('GECO: JWT_SECRET assente o troppo debole (minimo 32 caratteri) con APP_ENV=production');
        echo json_encode(['error' => 'Configurazione server non valida']);
        exit;
    }
}

// Costruisce il DI container
$containerBuilder = new ContainerBuilder();

if ($isProduction) {
    $containerBuilder->enableCompilation(__DIR__ . '/../var/cache');
}

// Carica le definizioni del container
$dependencies = require __DIR__ . '/../config/dependencies.php';
$dependencies($containerBuilder);

$container = $containerBuilder->build();

// Migrazioni del database: al primo accesso dopo un aggiornamento applica quelle
// mancanti (sql/migrations/). Disattivabile con AUTO_MIGRATE=0 (poi: php bin/migrate.php).
if (($_ENV['AUTO_MIGRATE'] ?? '1') !== '0') {
    try {
        (new \Geco\Support\Migrator($container->get(MeekroDB::class), __DIR__ . '/../sql/migrations'))->run();
    } catch (\Throwable $e) {
        error_log('GECO: aggiornamento del database non riuscito: ' . $e->getMessage());
        http_response_code(503);
        header('Content-Type: application/json');
        header('Retry-After: 30');
        $en = stripos($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', 'en') === 0;
        echo json_encode(['error' => $en
            ? 'Database update failed: check the server log'
            : 'Aggiornamento del database non riuscito: controllare il log del server']);
        exit;
    }
}

// Modalità standalone (STANDALONE=1): solo su un database mono-company senza SuperAdmin.
// Su un'installazione SaaS l'app non si avvia (per passare a standalone: esportare i dati e reinstallare).
if (\Geco\Support\Standalone::enabled()) {
    $standaloneError = \Geco\Support\Standalone::verify($container->get(MeekroDB::class));
    if ($standaloneError !== null) {
        error_log('GECO: ' . $standaloneError . ' — avvio rifiutato. Rimuovere STANDALONE dal .env oppure reinstallare.');
        http_response_code(503);
        header('Content-Type: application/json');
        $en = stripos($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', 'en') === 0;
        echo json_encode(['error' => $en
            ? 'Invalid configuration: STANDALONE mode on a SaaS database (check the server log)'
            : 'Configurazione non valida: modalità STANDALONE su un database SaaS (controllare il log del server)']);
        exit;
    }
}

// Crea l'app con il container
AppFactory::setContainer($container);
$app = AppFactory::create();

// Middleware globali (ordine: prima registrato = ultimo eseguito)
$middleware = require __DIR__ . '/../config/middleware.php';
$middleware($app);

// Route
$routes = require __DIR__ . '/../config/routes.php';
$routes($app);

$app->run();
