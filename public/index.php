<?php
declare(strict_types=1);

use DI\ContainerBuilder;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';

// Carica le variabili d'ambiente dal file .env
$dotenv = __DIR__ . '/../.env';
if (file_exists($dotenv)) {
    foreach (parse_ini_file($dotenv) as $key => $value) {
        $_ENV[$key] = $value;
    }
}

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
