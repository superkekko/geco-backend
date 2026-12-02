<?php

declare(strict_types=1);

namespace Geco\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Decodifica automaticamente il body JSON e lo rende disponibile
 * come parsed body (come se fosse un form POST).
 */
class JsonBodyParserMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $contentType = $request->getHeaderLine('Content-Type');

        if (str_contains($contentType, 'application/json')) {
            $body    = (string) $request->getBody();
            $decoded = json_decode($body, true);

            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $request = $request->withParsedBody($decoded);
            }
        }

        return $handler->handle($request);
    }
}
