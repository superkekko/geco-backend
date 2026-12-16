<?php
declare(strict_types=1);
namespace Geco\Controllers;
use Geco\Services\ClientService;
use Geco\Services\AccessService;
use Geco\Services\EventService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class ClientController extends BaseController
{
    public function __construct(
        private readonly ClientService $clientService,
        private readonly AccessService $accessService,
        private readonly EventService  $eventService,
    ) {}

    // GET /api/clients
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user    = $this->currentUser($request);
        $clients = $this->clientService->listForUser($user, $request->getQueryParams());
        return $this->ok($response, $clients);
    }

    // GET /api/clients/{id}
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canAccessResource($user, $id, 'client')) {
            return $this->forbidden($response);
        }
        $client = $this->clientService->findById($id, $user['company_id']);
        return $client ? $this->ok($response, $client) : $this->notFound($response, 'Cliente non trovato');
    }

    // POST /api/clients
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'client-add')) {
            return $this->forbidden($response);
        }
        $body   = $request->getParsedBody() ?? [];
        $errors = $this->clientService->validate($body, false, (int) $user['company_id']);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        $client = $this->clientService->create($body, $user);
        $this->eventService->addEvent('client_add', (int)$client['id'], $user['usr_id']);
        return $this->created($response, $client);
    }

    // PUT /api/clients/{id}
    // Gestisce: client, stato, person (add/edit/delete), note (add/edit/delete)
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $id     = (int) $args['id'];
        $body   = $request->getParsedBody() ?? [];
        $action = $body['action'] ?? 'client';

        if (!$this->accessService->canAccessResource($user, $id, 'client')) {
            return $this->forbidden($response);
        }

        return match ($action) {
            'client' => $this->handleUpdate($id, $body, $user, $response),
            'stato'  => $this->handleStatusChange($id, $body, $user, $response),

            'add-person'    => $this->handleAddPerson($id, $body, $user, $response),
            'edit-person'   => $this->handleEditPerson($id, $body, $user, $response),
            'delete-person' => $this->handleDeletePerson($id, $body, $response),

            'add-note'    => $this->handleAddNote($id, $body, $user, $response),
            'edit-note'   => $this->handleEditNote($id, $body, $user, $response),
            'delete-note' => $this->handleDeleteNote($id, $body, $user, $response),

            default => $this->badRequest($response, "Azione '$action' non riconosciuta"),
        };
    }

    // DELETE /api/clients/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canDo($user, 'client-delete')) {
            return $this->forbidden($response);
        }
        if (!$this->accessService->canAccessResource($user, $id, 'client')) {
            return $this->forbidden($response);
        }
        if (!$this->clientService->canDelete($id)) {
            return $this->badRequest($response, 'Il cliente ha progetti, fatture o preventivi collegati e non può essere eliminato');
        }
        $this->clientService->delete($id);
        return $this->noContent($response);
    }

    // ---------------------------------------------------------------
    // Handlers privati
    // ---------------------------------------------------------------

    private function handleUpdate(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'client-edit')) {
            return $this->forbidden($response);
        }
        $errors = $this->clientService->validate($body, true, (int) $user['company_id']);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        $client = $this->clientService->update($id, $body, $user);
        return $client ? $this->ok($response, $client) : $this->notFound($response);
    }

    private function handleStatusChange(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'client-edit')) {
            return $this->forbidden($response);
        }
        if (empty($body['status'])) {
            return $this->badRequest($response, 'Campo status obbligatorio');
        }
        $client = $this->clientService->changeStatus($id, $body['status'], $user);
        if ($client) {
            $this->eventService->addEvent('client_stato', $id, $user['usr_id'], "Nuovo stato: {$body['status']}");
        }
        return $client ? $this->ok($response, $client) : $this->notFound($response);
    }

    private function handleAddPerson(int $clientId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['nominativo'])) {
            return $this->badRequest($response, 'Il nominativo è obbligatorio');
        }
        return $this->created($response, $this->clientService->addPerson($clientId, $body, $user));
    }

    private function handleEditPerson(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['person_id'])) {
            return $this->badRequest($response, 'person_id obbligatorio');
        }
        $result = $this->clientService->editPerson($parentId, (int)$body['person_id'], $body, $user);
        return $result ? $this->ok($response, $result) : $this->notFound($response, 'Persona non trovata');
    }

    private function handleDeletePerson(int $parentId, array $body, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['person_id'])) {
            return $this->badRequest($response, 'person_id obbligatorio');
        }
        $this->clientService->deletePerson($parentId, (int)$body['person_id']);
        return $this->noContent($response);
    }

    private function handleAddNote(int $clientId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['nota'])) {
            return $this->badRequest($response, 'Il testo della nota è obbligatorio');
        }
        $note = $this->clientService->addNote($clientId, $body, $user);
        $this->eventService->addEvent('client_note', $clientId, $user['usr_id'], $body['nota']);
        return $this->created($response, $note);
    }

    private function handleEditNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id']) || empty($body['nota'])) {
            return $this->badRequest($response, 'note_id e nota sono obbligatori');
        }
        if (!$this->clientService->editNote($parentId, (int)$body['note_id'], $body['nota'], $user)) {
            return $this->forbidden($response, 'Puoi modificare solo le note che hai inserito');
        }
        return $this->ok($response, ['message' => 'Nota aggiornata']);
    }

    private function handleDeleteNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id'])) {
            return $this->badRequest($response, 'note_id obbligatorio');
        }
        if (!$this->clientService->deleteNote($parentId, (int)$body['note_id'], $user)) {
            return $this->forbidden($response, 'Puoi eliminare solo le note che hai inserito');
        }
        return $this->noContent($response);
    }
}
