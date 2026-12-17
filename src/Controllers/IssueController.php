<?php
declare(strict_types=1);
namespace Geco\Controllers;
use Geco\Services\IssueService;
use Geco\Services\AccessService;
use Geco\Services\EventService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class IssueController extends BaseController
{
    public function __construct(
        private readonly IssueService  $issueService,
        private readonly AccessService $accessService,
        private readonly EventService  $eventService,
    ) {}

    // GET /api/issues
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $issues = $this->issueService->listForUser($user, $request->getQueryParams());
        return $this->ok($response, $issues);
    }

    // GET /api/issues/{id}
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canAccessResource($user, $id, 'issue')) {
            return $this->forbidden($response);
        }
        $issue = $this->issueService->findById($id, $user['company_id']);
        return $issue ? $this->ok($response, $issue) : $this->notFound($response, 'Issue non trovata');
    }

    // POST /api/issues
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'issue-add')) {
            return $this->forbidden($response);
        }
        $body   = $request->getParsedBody() ?? [];
        $errors = $this->issueService->validate($body, companyId: (int) $user['company_id']);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        if (!$this->accessService->referencesInCompany($user, $body, ['id_progetto' => 'project', 'id_task' => 'task', 'id_padre' => 'issue'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }
        $issue = $this->issueService->create($body, $user);
        $this->eventService->addEvent('issue_add', (int)$issue['id'], $user['usr_id']);
        return $this->created($response, $issue);
    }

    // PUT /api/issues/{id}
    // Gestisce anche: stato, note (add/edit/delete), watcher (add/remove)
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $id     = (int) $args['id'];
        $body   = $request->getParsedBody() ?? [];
        $action = $body['action'] ?? 'issue';

        if (!$this->accessService->canAccessResource($user, $id, 'issue')) {
            return $this->forbidden($response);
        }

        if ($action === 'issue' && !$this->accessService->referencesInCompany($user, $body, ['id_progetto' => 'project', 'id_task' => 'task', 'id_padre' => 'issue'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }

        return match ($action) {

            'issue' => $this->handleUpdate($id, $body, $user, $response),
            'stato' => $this->handleStatusChange($id, $body, $user, $response),

            'add-note' => $this->handleAddNote($id, $body, $user, $response),
            'edit-note' => $this->handleEditNote($id, $body, $user, $response),
            'delete-note' => $this->handleDeleteNote($id, $body, $user, $response),

            'add-watcher'    => $this->handleAddWatcher($id, $body, $user, $response),
            'remove-watcher' => $this->handleRemoveWatcher($id, $body, $user, $response),

            default => $this->badRequest($response, "Azione '{$action}' non riconosciuta"),
        };
    }

    // DELETE /api/issues/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canDo($user, 'issue-delete')) {
            return $this->forbidden($response);
        }
        if (!$this->accessService->canAccessResource($user, $id, 'issue')) {
            return $this->forbidden($response);
        }
        if (!$this->issueService->canDelete($id)) {
            return $this->badRequest($response, 'Impossibile eliminare: la issue ha sub-issue collegate');
        }
        $this->issueService->delete($id);
        return $this->noContent($response);
    }

    // ---------------------------------------------------------------
    // Handlers privati per le azioni di update
    // ---------------------------------------------------------------

    private function handleUpdate(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'issue-edit')) {
            return $this->forbidden($response);
        }
        $errors = $this->issueService->validate($body, isUpdate: true, companyId: (int) $user['company_id']);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        $issue = $this->issueService->update($id, $body, $user);
        return $issue ? $this->ok($response, $issue) : $this->notFound($response);
    }

    private function handleStatusChange(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'issue-edit')) {
            return $this->forbidden($response);
        }
        if (empty($body['stato'])) {
            return $this->badRequest($response, 'Campo stato obbligatorio');
        }
        $issue = $this->issueService->update($id, ['stato' => $body['stato']], $user);
        if ($issue) {
            $this->eventService->addEvent('issue_stato', $id, $user['usr_id'], "Nuovo stato: {$body['stato']}");
        }
        return $issue ? $this->ok($response, $issue) : $this->notFound($response);
    }

    private function handleAddNote(int $issueId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['nota'])) {
            return $this->badRequest($response, 'Il testo della nota è obbligatorio');
        }
        $note = $this->issueService->addNote($issueId, $body['nota'], $user);
        $this->eventService->addEvent('issue_note', $issueId, $user['usr_id'], $body['nota']);
        return $this->created($response, $note);
    }

    private function handleEditNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id']) || empty($body['nota'])) {
            return $this->badRequest($response, 'note_id e nota sono obbligatori');
        }
        if (!$this->issueService->editNote($parentId, (int)$body['note_id'], $body['nota'], $user)) {
            return $this->forbidden($response, 'Puoi modificare solo le note che hai inserito');
        }
        return $this->ok($response, ['message' => 'Nota aggiornata']);
    }

    private function handleDeleteNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id'])) {
            return $this->badRequest($response, 'note_id obbligatorio');
        }
        if (!$this->issueService->deleteNote($parentId, (int)$body['note_id'], $user)) {
            return $this->forbidden($response, 'Puoi eliminare solo le note che hai inserito');
        }
        return $this->noContent($response);
    }

    private function handleAddWatcher(int $issueId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['username'])) {
            return $this->badRequest($response, 'username obbligatorio');
        }
        $this->issueService->addWatcher($issueId, $body['username'], $user);
        return $this->ok($response, ['message' => 'Watcher aggiunto']);
    }

    private function handleRemoveWatcher(int $issueId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['username'])) {
            return $this->badRequest($response, 'username obbligatorio');
        }
        $this->issueService->removeWatcher($issueId, $body['username'], $user);
        return $this->noContent($response);
    }
}
