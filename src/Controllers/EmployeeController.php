<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\EmployeeService;
use Geco\Services\AccessService;
use Geco\Services\EventService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class EmployeeController extends BaseController
{
    public function __construct(
        private readonly EmployeeService $employeeService,
        private readonly AccessService   $accessService,
        private readonly EventService    $eventService,
    ) {}

    // GET /api/employees
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        return $this->ok($response, $this->employeeService->listForUser($user, $request->getQueryParams()));
    }

    // GET /api/employees/{id}
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canAccessResource($user, $id, 'employee')) {
            return $this->forbidden($response);
        }
        $employee = $this->employeeService->findById($id, $user['company_id']);
        return $employee ? $this->ok($response, $employee) : $this->notFound($response, 'Dipendente non trovato');
    }

    // POST /api/employees
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'employee-add')) {
            return $this->forbidden($response);
        }
        $body   = $request->getParsedBody() ?? [];
        $errors = $this->employeeService->validate($body);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        if (!$this->accessService->userLinkableInCompany($user, $body['usr_id'] ?? null)) {
            return $this->badRequest($response, 'Utente da collegare non valido');
        }
        if ($this->employeeService->isUserLinkedElsewhere($body['usr_id'] ?? null, (int) $user['company_id'])) {
            return $this->badRequest($response, 'Utente già collegato a un altro dipendente');
        }
        $employee = $this->employeeService->create($body, $user);
        $this->eventService->addEvent('employee_add', (int)$employee['id'], $user['usr_id']);
        return $this->created($response, $employee);
    }

    // PUT /api/employees/{id}
    // Gestisce: employee, user (dati account collegato), stato, note (add/edit/delete)
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $id     = (int) $args['id'];
        $body   = $request->getParsedBody() ?? [];
        $action = $body['action'] ?? 'employee';

        if (!$this->accessService->canAccessResource($user, $id, 'employee')) {
            return $this->forbidden($response);
        }

        if ($action === 'employee' && !$this->accessService->userLinkableInCompany($user, $body['usr_id'] ?? null)) {
            return $this->badRequest($response, 'Utente da collegare non valido');
        }

        return match ($action) {
            'employee' => $this->handleUpdate($id, $body, $user, $response),
            'user'     => $this->handleUpdateLinkedUser($id, $body, $user, $response),
            'stato'    => $this->handleStatusChange($id, $body, $user, $response),

            'add-note'    => $this->handleAddNote($id, $body, $user, $response),
            'edit-note'   => $this->handleEditNote($id, $body, $user, $response),
            'delete-note' => $this->handleDeleteNote($id, $body, $user, $response),

            default => $this->badRequest($response, "Azione '$action' non riconosciuta"),
        };
    }

    // DELETE /api/employees/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canDo($user, 'employee-delete')) {
            return $this->forbidden($response);
        }
        $employee = $this->employeeService->findById($id, $user['company_id']);
        if (!$employee) {
            return $this->notFound($response, 'Dipendente non trovato');
        }
        if (empty($employee['can_delete'])) {
            return $this->badRequest($response, 'Il dipendente è collegato a un account utente attivo e non può essere eliminato');
        }
        $this->employeeService->delete($id);
        return $this->noContent($response);
    }

    // ---------------------------------------------------------------
    // Handlers privati
    // ---------------------------------------------------------------

    private function handleUpdate(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'employee-edit')) {
            return $this->forbidden($response);
        }
        $errors = $this->employeeService->validate($body, isUpdate: true);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        if (!empty($body['usr_id'])) {
            if (!$this->accessService->userLinkableInCompany($user, $body['usr_id'])) {
                return $this->badRequest($response, 'Utente da collegare non valido');
            }
            if ($this->employeeService->isUserLinkedElsewhere($body['usr_id'], (int) $user['company_id'], $id)) {
                return $this->badRequest($response, 'Utente già collegato a un altro dipendente');
            }
        }
        $employee = $this->employeeService->update($id, $body, $user);
        return $employee ? $this->ok($response, $employee) : $this->notFound($response);
    }

    private function handleUpdateLinkedUser(int $employeeId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'employee-edit')) {
            return $this->forbidden($response);
        }
        if (empty($body['user_id'])) {
            return $this->badRequest($response, 'user_id obbligatorio');
        }
        $result = $this->employeeService->updateLinkedUser($employeeId, (int) $body['user_id'], $body, $user);
        if (!$result['success']) {
            return $this->notFound($response, $result['message']);
        }
        return $this->ok($response, $this->employeeService->findById($employeeId, $user['company_id']));
    }

    private function handleStatusChange(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'employee-edit')) {
            return $this->forbidden($response);
        }
        if (empty($body['status'])) {
            return $this->badRequest($response, 'Campo status obbligatorio');
        }
        $employee = $this->employeeService->changeStatus($id, $body['status'], $user);
        if ($employee) {
            $this->eventService->addEvent('employee_stato', $id, $user['usr_id'], "Nuovo stato: {$body['status']}");
        }
        return $employee ? $this->ok($response, $employee) : $this->notFound($response);
    }

    private function handleAddNote(int $employeeId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['nota'])) {
            return $this->badRequest($response, 'Il testo della nota è obbligatorio');
        }
        $note = $this->employeeService->addNote($employeeId, $body, $user);
        $this->eventService->addEvent('employee_note', $employeeId, $user['usr_id'], $body['nota']);
        return $this->created($response, $note);
    }

    private function handleEditNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id']) || empty($body['nota'])) {
            return $this->badRequest($response, 'note_id e nota sono obbligatori');
        }
        if (!$this->employeeService->editNote($parentId, (int)$body['note_id'], $body['nota'], $user)) {
            return $this->forbidden($response, 'Puoi modificare solo le note che hai inserito');
        }
        return $this->ok($response, ['message' => 'Nota aggiornata']);
    }

    private function handleDeleteNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id'])) {
            return $this->badRequest($response, 'note_id obbligatorio');
        }
        if (!$this->employeeService->deleteNote($parentId, (int)$body['note_id'], $user)) {
            return $this->forbidden($response, 'Puoi eliminare solo le note che hai inserito');
        }
        return $this->noContent($response);
    }
}
