<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\AccessService;
use Geco\Services\SiteService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Sedi della company con festività dedicate. Lettura per tutti, gestione solo Admin. */
class SiteController extends BaseController
{
    public function __construct(
        private readonly SiteService $siteService,
        private readonly AccessService $accessService,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        return $this->ok($response, $this->siteService->list((int) $user['company_id']));
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->store($request, $response, null);
    }

    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->store($request, $response, (int) $args['id']);
    }

    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'site-manage')) {
            return $this->forbidden($response);
        }
        if (!$this->siteService->delete((int) $args['id'], (int) $user['company_id'])) {
            return $this->notFound($response, 'Sede non trovata');
        }
        return $this->ok($response, ['message' => 'Sede eliminata']);
    }

    private function store(ServerRequestInterface $request, ResponseInterface $response, ?int $id): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'site-manage')) {
            return $this->forbidden($response);
        }
        $res = $this->siteService->save($id, (int) $user['company_id'], $request->getParsedBody() ?? []);
        if ($res['errors']) {
            if ($res['errors'] === ['Sede non trovata']) {
                return $this->notFound($response, 'Sede non trovata');
            }
            return $this->badRequest($response, 'Dati non validi', $res['errors']);
        }
        return $id === null ? $this->created($response, $res['data']) : $this->ok($response, $res['data']);
    }
}
