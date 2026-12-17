<?php
declare(strict_types=1);
namespace Geco\Controllers;
use Geco\Services\TimesheetService;
use Geco\Services\AccessService;
use Geco\Services\EventService;
use Geco\Services\TimesheetExportService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class TimesheetController extends BaseController
{
    public function __construct(
        private readonly TimesheetService $timesheetService,
        private readonly AccessService    $accessService,
        private readonly EventService     $eventService,
        private readonly TimesheetExportService $exportService,
    ) {}

    // GET /api/timesheets/counters — contatori ferie/permessi (propri +
    // elenco completo per chi ha visibilità piena, vedi
    // TimesheetService::getLeaveCounters())
    public function counters(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        $data = $this->timesheetService->getLeaveCounters($user);
        return $this->ok($response, $data);
    }

    // GET /api/timesheets
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        $list = $this->timesheetService->listForUser($user, $request->getQueryParams());

        return $this->ok($response, $list);
    }

    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private function xlsx(ResponseInterface $response, string $data, string $filename): ResponseInterface
    {
        $response->getBody()->write($data);
        return $response
            ->withHeader('Content-Type', self::XLSX)
            ->withHeader('Content-Disposition', "attachment; filename=\"{$filename}\"")
            ->withHeader('Content-Length', (string) strlen($data));
    }

    // GET /api/timesheets/export — riepilogo Excel (stessi filtri dell'elenco)
    public function exportSummary(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        [$data, $name] = $this->exportService->summary($user, $request->getQueryParams());
        return $this->xlsx($response, $data, $name);
    }

    // GET /api/timesheets/{id}/xlsx — dettaglio Excel di un singolo timesheet
    public function exportDetail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->timesheetService->userCanAccess($user, $id)) {
            return $this->forbidden($response);
        }
        $res = $this->exportService->detail($id);
        if ($res === null) {
            return $this->notFound($response, 'Timesheet non trovato');
        }
        return $this->xlsx($response, $res[0], $res[1]);
    }

    // GET /api/timesheets/{id}
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->timesheetService->userCanAccess($user, $id)) {
            return $this->forbidden($response);
        }
        $data = $this->timesheetService->findById($id);
        return $data ? $this->ok($response, $data) : $this->notFound($response, 'Timesheet non trovato');
    }

    // POST /api/timesheets — Genera un nuovo timesheet
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'timesheet-add')) {
            return $this->forbidden($response);
        }
        $body   = $request->getParsedBody() ?? [];

        // "Conto terzi": generare il timesheet di un altro utente è permesso
        // solo a chi ha 'timesheet-add-others' (Human Resource e Accounting,
        // oltre ad Admin/SuperAdmin che passano comunque per il wildcard
        // '*') — altrimenti chiunque con 'timesheet-add' (praticamente
        // tutti, compreso il gruppo User) potrebbe generare rapportini per
        // chiunque.
        $targetUserId = $body['user_id'] ?? $user['usr_id'];
        if ($targetUserId !== $user['usr_id'] && !$this->accessService->canDo($user, 'timesheet-add-others')) {
            return $this->forbidden($response);
        }

        $errors = $this->timesheetService->validate($body);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        $result = $this->timesheetService->generate($body, $user);
        if (!$result['success']) {
            return $this->badRequest($response, $result['message']);
        }
        return $this->created($response, $result['data']);
    }

    // PUT /api/timesheets/{id}
    // Gestisce: add-entry, edit-entry, delete-entry,
    //           change-status, add-expense, edit-expense, delete-expense
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $id     = (int) $args['id'];
        $body   = $request->getParsedBody() ?? [];
        $action = $body['action'] ?? '';

        if (!$this->timesheetService->userCanAccess($user, $id)) {
            return $this->forbidden($response);
        }

        // Le sotto-risorse (righe e spese) devono appartenere al timesheet
        // autorizzato sopra: gli id arrivano dal body e non vanno mai
        // considerati fidati.
        $ts = $this->timesheetService;
        if (in_array($action, ['add-entry', 'edit-entry'], true)
            && !$this->accessService->referencesInCompany($user, $body, ['id_project' => 'project'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }

        $foreign = match ($action) {
            'edit-entry', 'delete-entry' => !$ts->entryBelongsTo($id, (int) ($body['entry_id'] ?? 0)),
            'add-expense'                => !$ts->entryBelongsTo($id, (int) ($body['detail_id'] ?? 0)),
            'edit-expense'               => !$ts->expenseBelongsTo($id, (int) ($body['expense_id'] ?? 0))
                                            || (isset($body['timesh_detail_id']) && !$ts->entryBelongsTo($id, (int) $body['timesh_detail_id'])),
            'delete-expense'             => !$ts->expenseBelongsTo($id, (int) ($body['expense_id'] ?? 0)),
            default                      => false,
        };
        if ($foreign) {
            return $this->notFound($response, 'Elemento non trovato in questo timesheet');
        }

        $result = match ($action) {
            'add-entry'      => $this->timesheetService->addEntry($id, $body, $user),
            'edit-entry'     => $this->timesheetService->editEntry((int)($body['entry_id'] ?? 0), $body, $user),
            'delete-entry'   => $this->timesheetService->deleteEntry((int)($body['entry_id'] ?? 0)),
            'change-status'  => $this->handleStatusChange($id, $body, $user),
            'add-expense'    => $this->timesheetService->addExpense((int)($body['detail_id'] ?? 0), $body, $user),
            'edit-expense'   => $this->timesheetService->editExpense((int)($body['expense_id'] ?? 0), $body, $user),
            'delete-expense' => $this->timesheetService->deleteExpense((int)($body['expense_id'] ?? 0), $user),
            default          => ['success' => false, 'message' => "Azione '$action' non riconosciuta", 'errors' => [], 'data' => null],
        };

        if (!$result['success']) {
            return $this->badRequest($response, $result['message'], $result['errors'] ?? []);
        }

        if ($action === 'change-status') {
            $this->eventService->addEvent('timesheet_stato', $id, $user['usr_id']);
        }

        return $this->ok($response, $result['data'] ?? []);
    }

    private function handleStatusChange(int $id, array $body, array $user): array
    {
        $newStatus = $body['status'] ?? '';
        if ($newStatus === 'approvato' && !$this->accessService->canDo($user, 'timesh-approve')) {
            return ['success' => false, 'message' => 'Non hai i permessi per approvare', 'errors' => [], 'data' => null];
        }
        return $this->timesheetService->changeStatus($id, $newStatus, $user);
    }
}