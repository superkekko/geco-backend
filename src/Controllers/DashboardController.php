<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\DashboardService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class DashboardController extends BaseController
{
    public function __construct(
        private readonly DashboardService $dashboardService,
    ) {}

    // GET /api/dashboard
    // Restituisce le dashboard disponibili e la preferita
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user      = $this->currentUser($request);
        $available = $this->dashboardService->availableFor($user);

        // La preferenza va letta fresca dal DB (vedi DashboardService::defaultFor):
        // il JWT non la contiene, quindi qui non verrebbe mai vista una modifica
        // fatta dal profilo senza rifare login. Se la dashboard salvata non è (più)
        // tra quelle disponibili per l'utente, ripieghiamo sulla prima disponibile.
        $saved   = $this->dashboardService->defaultFor($user);
        $default = ($saved !== null && in_array($saved, $available, true))
            ? $saved
            : ($available[0] ?? null);

        return $this->ok($response, [
            'available' => $available,
            'default'   => $default,
        ]);
    }

    // GET /api/dashboard/{type}
    // type: operation | project | prjSummary | sell | sellSummary | hr | accounting | admin | superadmin
    public function byType(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $type = $args['type'] ?? '';

        // Verifica che la dashboard richiesta sia accessibile all'utente
        $available = $this->dashboardService->availableFor($user);
        if (!in_array($type, $available, true)) {
            return $this->forbidden($response, "Dashboard '$type' non accessibile");
        }

        $data = match ($type) {
            'operation'   => $this->dashboardService->operation($user),
            'project'     => $this->dashboardService->project($user, isSupervisor: false),
            'prjSummary'  => $this->dashboardService->project($user, isSupervisor: true),
            'sell'        => $this->dashboardService->sell($user, isSupervisor: false),
            'sellSummary' => $this->dashboardService->sell($user, isSupervisor: true),
            'hr'          => $this->dashboardService->hr($user),
            'accounting'  => $this->dashboardService->accounting($user),
            'admin'       => $this->dashboardService->admin($user),
            'superadmin'  => $this->dashboardService->superadmin($user),
            default       => null,
        };

        if ($data === null) {
            return $this->notFound($response, "Dashboard '$type' non trovata");
        }

        return $this->ok($response, $data);
    }
}