<?php

declare(strict_types=1);

namespace Geco\Middleware;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use Firebase\JWT\BeforeValidException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class JwtMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $authHeader = $request->getHeaderLine('Authorization');

        if (empty($authHeader) || !str_starts_with($authHeader, 'Bearer ')) {
            return $this->unauthorized('Token mancante');
        }

        $token = substr($authHeader, 7);

        $settings = $this->container->get('settings');
        $secret   = $settings['jwt']['secret'];

        try {
            $decoded = JWT::decode($token, new Key($secret, 'HS256'));
        } catch (ExpiredException) {
            return $this->unauthorized('Token scaduto');
        } catch (SignatureInvalidException) {
            return $this->unauthorized('Token non valido');
        } catch (BeforeValidException) {
            return $this->unauthorized('Token non ancora valido');
        } catch (\UnexpectedValueException | \DomainException) {
            // Token malformato (es. JSON non valido nel payload): è un 401, non un errore del server
            return $this->unauthorized('Token non valido');
        }
        // Qualsiasi altra eccezione (errori PHP, container, ecc.)
        // viene lasciata propagare e gestita dall'ErrorMiddleware di Slim
        // restituendo un 500 corretto invece di un 401 fuorviante

        $request = $request
            ->withAttribute('jwt', $decoded)
            ->withAttribute('current_user', (array) $decoded->user);

        // Nessuna lingua esplicita nella richiesta: usa quella salvata sull'utente
        if (!$request->getAttribute('locale_explicit')) {
            \Geco\Support\I18n::setLocale($decoded->user->lang ?? null);
        }

        return $handler->handle($request);
    }

    private function unauthorized(string $message): ResponseInterface
    {
        /** @var ResponseFactoryInterface $factory */
        $factory  = $this->container->get(ResponseFactoryInterface::class);
        $response = $factory->createResponse(401);
        $response->getBody()->write(json_encode(\Geco\Support\I18n::translatePayload(['error' => $message])));
        return $response->withHeader('Content-Type', 'application/json');
    }
}