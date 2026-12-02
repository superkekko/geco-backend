<?php

declare(strict_types=1);

namespace Geco\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;

class CorsMiddleware implements MiddlewareInterface
{
    // Domini FE autorizzati — aggiungere quello di produzione nel .env
    private array $allowedOrigins;

    public function __construct()
    {
        $origins = $_ENV['CORS_ORIGINS'] ?? 'http://localhost:5173';
        $this->allowedOrigins = array_map('trim', explode(',', $origins));
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');

        // Preflight OPTIONS — risposta immediata senza passare ai controller
        if ($request->getMethod() === 'OPTIONS') {
            $response = (new ResponseFactory())->createResponse(204);
            return $this->addCorsHeaders($response, $origin);
        }

        $response = $handler->handle($request);
        return $this->addCorsHeaders($response, $origin);
    }

    private function addCorsHeaders(ResponseInterface $response, string $origin): ResponseInterface
    {
        // Risponde con l'origin specifico se è nella lista, altrimenti niente
        if (in_array($origin, $this->allowedOrigins, true)) {
            $response = $response
                ->withHeader('Access-Control-Allow-Origin', $origin)
                ->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        return $response
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS')
            ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With')
            // Di default il browser espone a JS solo un piccolo set di header "safelisted"
            // (Content-Type, Content-Length, ecc.) sulle risposte cross-origin — Content-Disposition
            // NON ne fa parte, va esposto esplicitamente. Senza questa riga, FileList.js/http.js
            // non riescono a leggere il nome file dal download (vedi res.headers.get('content-disposition')
            // in requestDownload()) e ripiegano sul nome generico 'download' senza estensione.
            ->withHeader('Access-Control-Expose-Headers', 'Content-Disposition, Content-Length')
            ->withHeader('Access-Control-Max-Age', '86400'); // cache preflight 24h
    }
}
