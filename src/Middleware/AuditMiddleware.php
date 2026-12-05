<?php

declare(strict_types=1);

namespace Geco\Middleware;

use Geco\Services\AuditService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteContext;

/**
 * Registra nel registro audit le richieste alle rotte sensibili elencate in ROUTES
 * (metodo + pattern della rotta → nome azione), con esito HTTP. Va montato DENTRO
 * il JwtMiddleware (così conosce l'utente). Registra anche i rifiuti (403/400):
 * i tentativi negati sono utili per accorgersi di chi "prova" azioni non sue.
 */
class AuditMiddleware implements MiddlewareInterface
{
    private const ROUTES = [
        'POST /api/users'                       => 'user.create',
        'PUT /api/users/{id:[0-9]+}'            => 'user.update',
        'DELETE /api/users/{id:[0-9]+}'         => 'user.delete',
        'POST /api/companies'                   => 'company.create',
        'PUT /api/companies/{id:[0-9]+}'        => 'company.update',
        'POST /api/employees'                   => 'employee.create',
        'PUT /api/employees/{id:[0-9]+}'        => 'employee.update',
        'DELETE /api/employees/{id:[0-9]+}'     => 'employee.delete',
        'POST /api/invoices'                    => 'invoice.create',
        'PUT /api/invoices/{id:[0-9]+}'         => 'invoice.update',
        'DELETE /api/invoices/{id:[0-9]+}'      => 'invoice.delete',
        'DELETE /api/projects/{id:[0-9]+}'      => 'project.delete',
        'DELETE /api/tasks/{id:[0-9]+}'         => 'task.delete',
        'DELETE /api/issues/{id:[0-9]+}'        => 'issue.delete',
        'DELETE /api/clients/{id:[0-9]+}'       => 'client.delete',
        'DELETE /api/quotations/{id:[0-9]+}'    => 'quotation.delete',
        'DELETE /api/schedule/{id:[0-9]+}'      => 'schedule.delete',
        'POST /api/files'                       => 'file.upload',
        'DELETE /api/files/{id:[0-9]+}'         => 'file.delete',
        'GET /api/export/{type}'                => 'data.export',
        'POST /api/import/{type}'               => 'data.import',
        'PUT /api/cron/{key}'                   => 'cron.update',
        'POST /api/cron/{key}/run'              => 'cron.run',
    ];

    public function __construct(private readonly AuditService $audit) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        try {
            $route = RouteContext::fromRequest($request)->getRoute();
            $key   = $route ? $request->getMethod() . ' ' . $route->getPattern() : '';
            if (isset(self::ROUTES[$key])) {
                $user   = $request->getAttribute('current_user', []);
                $args   = $route->getArguments();
                $target = trim(preg_replace('#^/api/#', '', preg_replace('#/\{[^}]+\}#', '', $route->getPattern())) . '/' . implode('/', $args), '/');
                $detail = $request->getMethod() === 'GET' ? '' : $this->audit->describeBody($request->getParsedBody());
                $this->audit->log(
                    self::ROUTES[$key],
                    $user['usr_id'] ?? null,
                    isset($user['company_id']) ? (int) $user['company_id'] : null,
                    AuditService::clientIp($request),
                    $target,
                    $detail,
                    $response->getStatusCode(),
                );
            }
        } catch (\Throwable) {
            // l'audit non deve mai rompere la richiesta
        }

        return $response;
    }
}
