<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\AccessService;
use Geco\Services\AuditService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** GET /api/audit-log — consultazione del registro azioni. Solo Admin (propria company) e SuperAdmin (tutte). */
class AuditController extends BaseController
{
    public function __construct(
        private readonly AuditService  $audit,
        private readonly AccessService $accessService,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user  = $this->currentUser($request);
        $super = $this->accessService->isSuperAdmin($user);
        // 'audit-log' non è assegnato a nessun ruolo: lo soddisfa solo il jolly '*' (Admin, SuperAdmin)
        if (!$super && !$this->accessService->canDo($user, 'audit-log')) {
            return $this->forbidden($response);
        }
        return $this->ok($response, $this->audit->list($user, $super, $request->getQueryParams()));
    }
}
