<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\QuotationService;
use Geco\Services\AccessService;
use Geco\Services\EventService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class QuotationController extends BaseController
{
    public function __construct(
        private readonly QuotationService $quotationService,
        private readonly AccessService    $accessService,
        private readonly EventService     $eventService,
    ) {}

    // GET /api/quotations
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user       = $this->currentUser($request);
        $quotations = $this->quotationService->listForUser($user, $request->getQueryParams());
        return $this->ok($response, $quotations);
    }

    // GET /api/quotations/{id}
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canAccessResource($user, $id, 'quotation')) {
            return $this->forbidden($response);
        }
        $quotation = $this->quotationService->findById($id, $user['company_id']);
        return $quotation ? $this->ok($response, $quotation) : $this->notFound($response, 'Preventivo non trovato');
    }

    // POST /api/quotations
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'quotation-add')) {
            return $this->forbidden($response);
        }
        $body   = $request->getParsedBody() ?? [];
        $errors = $this->quotationService->validate($body);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        if (!$this->accessService->referencesInCompany($user, $body, ['client_id' => 'client'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }

        return $this->created($response, $this->quotationService->create($body, $user));
    }

    // PUT /api/quotations/{id}
    // Gestisce: quotation, stato, activity (add/edit/delete), note (add/edit/delete)
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $id     = (int) $args['id'];
        $body   = $request->getParsedBody() ?? [];
        $action = $body['action'] ?? 'quotation';

        if (!$this->accessService->canAccessResource($user, $id, 'quotation')) {
            return $this->forbidden($response);
        }

        if ($action === 'quotation' && !$this->accessService->referencesInCompany($user, $body, ['client_id' => 'client'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }

        return match ($action) {
            'quotation' => $this->handleUpdate($id, $body, $user, $response),
            'stato'     => $this->handleStatusChange($id, $body, $user, $response),

            'add-activity'    => $this->handleAddActivity($id, $body, $user, $response),
            'edit-activity'   => $this->handleEditActivity($id, $body, $user, $response),
            'delete-activity' => $this->handleDeleteActivity($id, $body, $response),

            'add-note'    => $this->handleAddNote($id, $body, $user, $response),
            'edit-note'   => $this->handleEditNote($id, $body, $user, $response),
            'delete-note' => $this->handleDeleteNote($id, $body, $user, $response),

            default => $this->badRequest($response, "Azione '$action' non riconosciuta"),
        };
    }

    // DELETE /api/quotations/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canDo($user, 'quotation-delete')) {
            return $this->forbidden($response);
        }
        if (!$this->accessService->canAccessResource($user, $id, 'quotation')) {
            return $this->forbidden($response);
        }
        $this->quotationService->delete($id);
        return $this->noContent($response);
    }

    // ---------------------------------------------------------------
    // Handlers privati
    // ---------------------------------------------------------------

    private function handleUpdate(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'quotation-edit')) {
            return $this->forbidden($response);
        }
        $errors = $this->quotationService->validate($body, isUpdate: true);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        $quotation = $this->quotationService->update($id, $body, $user);
        return $quotation ? $this->ok($response, $quotation) : $this->notFound($response);
    }

    private function handleStatusChange(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'quotation-edit')) {
            return $this->forbidden($response);
        }
        if (empty($body['stato'])) {
            return $this->badRequest($response, 'Campo stato obbligatorio');
        }
        $quotation = $this->quotationService->changeStatus($id, $body['stato'], $user);
        if ($quotation) {
            $this->eventService->addEvent('quotation_stato', $id, $user['usr_id'], "Nuovo stato: {$body['stato']}");
        }
        return $quotation ? $this->ok($response, $quotation) : $this->notFound($response);
    }

    private function handleAddActivity(int $quotationId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['descrizione'])) {
            return $this->badRequest($response, 'La descrizione dell\'attività è obbligatoria');
        }
        return $this->created($response, $this->quotationService->addActivity($quotationId, $body, $user));
    }

    private function handleEditActivity(int $quotationId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['activity_id'])) {
            return $this->badRequest($response, 'activity_id obbligatorio');
        }
        $result = $this->quotationService->editActivity($quotationId, (int) $body['activity_id'], $body, $user);
        return $result ? $this->ok($response, $result) : $this->notFound($response, 'Attività non trovata');
    }

    private function handleDeleteActivity(int $parentId, array $body, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['activity_id'])) {
            return $this->badRequest($response, 'activity_id obbligatorio');
        }
        $this->quotationService->deleteActivity($parentId, (int) $body['activity_id']);
        return $this->noContent($response);
    }

    private function handleAddNote(int $quotationId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['nota'])) {
            return $this->badRequest($response, 'Il testo della nota è obbligatorio');
        }
        return $this->created($response, $this->quotationService->addNote($quotationId, $body, $user));
    }

    private function handleEditNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id']) || empty($body['nota'])) {
            return $this->badRequest($response, 'note_id e nota sono obbligatori');
        }
        if (!$this->quotationService->editNote($parentId, (int)$body['note_id'], $body['nota'], $user)) {
            return $this->forbidden($response, 'Puoi modificare solo le note che hai inserito');
        }
        return $this->ok($response, ['message' => 'Nota aggiornata']);
    }

    private function handleDeleteNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id'])) {
            return $this->badRequest($response, 'note_id obbligatorio');
        }
        if (!$this->quotationService->deleteNote($parentId, (int)$body['note_id'], $user)) {
            return $this->forbidden($response, 'Puoi eliminare solo le note che hai inserito');
        }
        return $this->noContent($response);
    }
}
