<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\AccessService;
use Geco\Services\StatusService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Stati personalizzabili di task e issue della propria company. */
class StatusController extends BaseController
{
    public function __construct(
        private readonly StatusService $statusService,
        private readonly AccessService $accessService,
    ) {}

    // GET /api/statuses/{entity}  (entity: task | issue) — qualsiasi utente autenticato
    public function index(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $entity = (string) $args['entity'];
        if (!in_array($entity, StatusService::ENTITIES, true)) {
            return $this->notFound($response, 'Risorsa non trovata');
        }
        $user = $this->currentUser($request);
        return $this->ok($response, $this->statusService->list((int) $user['company_id'], $entity));
    }

    // PUT /api/statuses/{entity}  body: { items: [{ id?, nome, finale }, ...] } — solo chi gestisce la company
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $entity = (string) $args['entity'];
        if (!in_array($entity, StatusService::ENTITIES, true)) {
            return $this->notFound($response, 'Risorsa non trovata');
        }
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'status-manage')) {
            return $this->forbidden($response);
        }
        $body  = $request->getParsedBody() ?? [];
        $items = $body['items'] ?? null;
        if (!is_array($items)) {
            return $this->badRequest($response, 'Dati non validi', ['items']);
        }
        $res = $this->statusService->save((int) $user['company_id'], $entity, $items);
        if ($res['errors']) {
            return $this->badRequest($response, 'Dati non validi', $res['errors']);
        }
        return $this->ok($response, $res['data']);
    }
}
