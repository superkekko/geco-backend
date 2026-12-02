<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\ExportService;
use Geco\Services\ImportService;
use Geco\Services\AccessService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Operazioni massive (export/import JSON).
 * Riservate a Admin/SuperAdmin: usa un permesso ('bulk-export'/'bulk-import') che
 * non viene mai assegnato esplicitamente a nessun ruolo — lo soddisfano solo i
 * ruoli con permesso jolly '*' (Admin, SuperAdmin), stesso meccanismo già usato
 * altrove per azioni amministrative senza dover toccare AccessService.
 */
class ExportImportController extends BaseController
{
    public function __construct(
        private readonly ExportService  $exportService,
        private readonly ImportService  $importService,
        private readonly AccessService  $accessService,
    ) {}

    // GET /api/export/{type}
    public function export(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'bulk-export')) {
            return $this->forbidden($response);
        }

        $type = $args['type'];
        if (!in_array($type, ExportService::TYPES, true)) {
            return $this->badRequest($response, "Tipo di export sconosciuto: '{$type}'. Validi: " . implode(', ', ExportService::TYPES));
        }

        $data = $this->exportService->export($type, $user['company_id']);
        return $this->ok($response, $data);
    }

    // POST /api/import/{type}
    public function import(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'bulk-import')) {
            return $this->forbidden($response);
        }

        $type = $args['type'];
        if ($type !== 'utenti') {
            return $this->badRequest($response, "Import non disponibile per '{$type}'. Al momento è supportato solo 'utenti'.");
        }

        $body = $request->getParsedBody() ?? [];
        $rows = $body['rows'] ?? null;

        if (!is_array($rows) || empty($rows)) {
            return $this->badRequest($response, "Il campo 'rows' è obbligatorio e deve essere un array non vuoto");
        }

        try {
            $result = $this->importService->importUsers($rows, $user);
        } catch (\InvalidArgumentException $e) {
            return $this->badRequest($response, $e->getMessage());
        }

        return $this->ok($response, $result);
    }
}
