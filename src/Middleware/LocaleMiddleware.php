<?php

declare(strict_types=1);

namespace Geco\Middleware;

use Geco\Support\I18n;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Imposta la lingua della risposta dall'header Accept-Language (il frontend lo invia
 * con la lingua scelta dall'utente, anche prima del login). Se l'header manca o non
 * contiene una lingua supportata, JwtMiddleware ripiega su `user.lang` del token.
 */
class LocaleMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $lang = I18n::fromAcceptLanguage($request->getHeaderLine('Accept-Language'));
        I18n::setLocale($lang ?? I18n::DEFAULT);
        $request = $request->withAttribute('locale_explicit', $lang !== null);
        return $handler->handle($request);
    }
}
