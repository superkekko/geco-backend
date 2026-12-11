<?php

declare(strict_types=1);

namespace Geco\Middleware;

use Psr\Http\Message\ResponseInterface;
use Slim\Exception\HttpException;
use Slim\Handlers\ErrorHandler;

class JsonErrorHandler extends ErrorHandler
{
    protected function respond(): ResponseInterface
    {
        $exception  = $this->exception;
        $statusCode = 500;
        $message    = 'Errore interno del server';

        if ($exception instanceof HttpException) {
            $statusCode = $exception->getCode();
            $message    = $exception->getMessage();
        }

        // In sviluppo aggiungi il trace, in produzione no
        $payload = ['error' => $message];
        if ($this->displayErrorDetails && !($exception instanceof HttpException)) {
            $payload['trace'] = $exception->getTraceAsString();
        }

        $response = $this->responseFactory->createResponse($statusCode);
        $response->getBody()->write(json_encode(\Geco\Support\I18n::translatePayload($payload), JSON_UNESCAPED_UNICODE));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
