<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\AccessService;
use Geco\Services\CronService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Pannello "Cron". Riservato a SuperAdmin: la
 * schedulazione dei job è infrastruttura condivisa della piattaforma SaaS,
 * non qualcosa che riguarda le singole company.
 */
class CronController extends BaseController
{
    public function __construct(
        private readonly CronService $cronService,
        private readonly AccessService $accessService,
    ) {}

    // GET /api/cron
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canManagePlatform($user)) {
            return $this->forbidden($response);
        }

        return $this->ok($response, $this->cronService->listJobs());
    }

    // PUT /api/cron/{key}  (body: { enabled: bool })
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canManagePlatform($user)) {
            return $this->forbidden($response);
        }

        $body   = $request->getParsedBody() ?? [];
        $result = $this->cronService->setEnabled($args['key'], (bool) ($body['enabled'] ?? false));

        return $result['success'] ? $this->ok($response, $result['data']) : $this->notFound($response, $result['message']);
    }

    // POST /api/cron/{key}/run
    public function run(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canManagePlatform($user)) {
            return $this->forbidden($response);
        }

        $result = $this->cronService->runNow($args['key']);

        return $result['success'] ? $this->ok($response, $result) : $this->badRequest($response, $result['message']);
    }
}
