<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Psr\Http\Message\ResponseInterface;

abstract class BaseController
{
    // ---------------------------------------------------------------
    // Helper di risposta — tutti i controller li ereditano
    // ---------------------------------------------------------------

    protected function json(ResponseInterface $response, mixed $data, int $status = 200): ResponseInterface
    {
        $response->getBody()->write(
            json_encode(\Geco\Support\I18n::translatePayload($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }

    protected function ok(ResponseInterface $response, mixed $data): ResponseInterface
    {
        return $this->json($response, $data, 200);
    }

    protected function created(ResponseInterface $response, mixed $data): ResponseInterface
    {
        return $this->json($response, $data, 201);
    }

    protected function noContent(ResponseInterface $response): ResponseInterface
    {
        return $response->withStatus(204);
    }

    protected function badRequest(ResponseInterface $response, string $message, array $errors = []): ResponseInterface
    {
        $body = ['error' => $message];
        if (!empty($errors)) {
            $body['validation'] = $errors;
        }
        return $this->json($response, $body, 400);
    }

    protected function unauthorized(ResponseInterface $response, string $message = 'Non autorizzato'): ResponseInterface
    {
        return $this->json($response, ['error' => $message], 401);
    }

    protected function tooManyRequests(ResponseInterface $response, int $retryMinutes): ResponseInterface
    {
        return $this->json($response, ['error' => "Troppe richieste. Riprova tra {$retryMinutes} minuti"], 429)
            ->withHeader('Retry-After', (string) ($retryMinutes * 60));
    }

    protected function forbidden(ResponseInterface $response, string $message = 'Accesso negato'): ResponseInterface
    {
        return $this->json($response, ['error' => $message], 403);
    }

    protected function notFound(ResponseInterface $response, string $message = 'Risorsa non trovata'): ResponseInterface
    {
        return $this->json($response, ['error' => $message], 404);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Estrae i dati utente iniettati dal JwtMiddleware.
     */
    protected function currentUser(mixed $request): array
    {
        return $request->getAttribute('current_user', []);
    }

    /**
     * Legge un parametro dalla query string con default opzionale.
     */
    protected function queryParam(mixed $request, string $key, mixed $default = null): mixed
    {
        return $request->getQueryParams()[$key] ?? $default;
    }

}
