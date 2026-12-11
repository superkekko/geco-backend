<?php

declare(strict_types=1);

use Geco\Middleware\CorsMiddleware;
use Geco\Middleware\JsonBodyParserMiddleware;
use Slim\App;
use Psr\Log\LoggerInterface;

return function (App $app): void {

    // Lingua della risposta (Accept-Language): dopo il parsing, prima di tutto il resto
    $app->addMiddleware(new \Geco\Middleware\LocaleMiddleware());

    // Parsing body JSON per tutte le richieste
    $app->addMiddleware(new JsonBodyParserMiddleware());

    // Routing middleware (obbligatorio in Slim 4)
    $app->addRoutingMiddleware();

    // CORS — deve stare vicino all'esterno dello stack
    $app->addMiddleware(new CorsMiddleware());

    // Error handler centralizzato
    $logger       = $app->getContainer()->get(LoggerInterface::class);
    $settings     = $app->getContainer()->get('settings');
    $isDev        = $settings['app']['env'] !== 'production';

    $errorMiddleware = $app->addErrorMiddleware(
        displayErrorDetails: $isDev,
        logErrors:           true,
        logErrorDetails:     $isDev,
        logger:              $logger,
    );

    // Handler personalizzato per restituire sempre JSON (mai HTML di errore)
    $errorMiddleware->setDefaultErrorHandler(
        new \Geco\Middleware\JsonErrorHandler($app->getCallableResolver(), $app->getResponseFactory(), $logger)
    );
};
