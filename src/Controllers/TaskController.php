<?php
declare(strict_types=1);
namespace Geco\Controllers;
use Geco\Services\TaskService;
use Geco\Services\AccessService;
use Geco\Services\EventService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class TaskController extends BaseController
{
    public function __construct(
        private readonly TaskService   $taskService,
        private readonly AccessService $accessService,
        private readonly EventService  $eventService,
    ) {}

    // GET /api/tasks
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user  = $this->currentUser($request);
        $tasks = $this->taskService->listForUser($user, $request->getQueryParams());
        return $this->ok($response, $tasks);
    }

    // GET /api/tasks/{id}
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canAccessResource($user, $id, 'task')) {
            return $this->forbidden($response);
        }
        $task = $this->taskService->findById($id, $user['company_id']);
        return $task ? $this->ok($response, $task) : $this->notFound($response, 'Task non trovato');
    }

    // POST /api/tasks
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'task-add')) {
            return $this->forbidden($response);
        }
        $body   = $request->getParsedBody() ?? [];
        $errors = $this->taskService->validate($body, companyId: (int) $user['company_id']);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        if (!$this->accessService->referencesInCompany($user, $body, ['id_progetto' => 'project', 'id_padre' => 'task'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }
        $task = $this->taskService->create($body, $user);
        $this->eventService->addEvent('task_add', (int)$task['id'], $user['usr_id']);
        return $this->created($response, $task);
    }

    // PUT /api/tasks/{id}
    // Gestisce: aggiornamento dati, cambio stato, note (add/edit), watcher
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $id     = (int) $args['id'];
        $body   = $request->getParsedBody() ?? [];
        $action = $body['action'] ?? 'task';

        if (!$this->accessService->canAccessResource($user, $id, 'task')) {
            return $this->forbidden($response);
        }

        if ($action === 'task' && !$this->accessService->referencesInCompany($user, $body, ['id_progetto' => 'project', 'id_padre' => 'task'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }

        return match ($action) {

            'task'  => $this->handleUpdate($id, $body, $user, $response),
            'stato' => $this->handleStatusChange($id, $body, $user, $response),

            'add-note'    => $this->handleAddNote($id, $body, $user, $response),
            'edit-note'   => $this->handleEditNote($id, $body, $user, $response),
            'delete-note' => $this->handleDeleteNote($id, $body, $user, $response),

            'add-watcher'    => $this->handleAddWatcher($id, $body, $user, $response),
            'remove-watcher' => $this->handleRemoveWatcher($id, $body, $user, $response),

            default => $this->badRequest($response, "Azione '{$action}' non riconosciuta"),
        };
    }

    // DELETE /api/tasks/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        if (!$this->accessService->canDo($user, 'task-delete')) {
            return $this->forbidden($response);
        }
        if (!$this->accessService->canAccessResource($user, $id, 'task')) {
            return $this->forbidden($response);
        }
        $this->taskService->delete($id, $user);
        return $this->noContent($response);
    }

    // GET /api/projects/{id}/tasks
    public function byProject(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user      = $this->currentUser($request);
        $projectId = (int) $args['id'];
        if (!$this->accessService->canAccessProject($user, $projectId)) {
            return $this->forbidden($response);
        }
        $tasks = $this->taskService->listByProject($projectId, $user);
        return $this->ok($response, $tasks);
    }

    // ---------------------------------------------------------------
    // Handlers privati
    // ---------------------------------------------------------------

    private function handleUpdate(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'task-edit')) {
            return $this->forbidden($response);
        }
        $errors = $this->taskService->validate($body, isUpdate: true, companyId: (int) $user['company_id']);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        $task = $this->taskService->update($id, $body, $user);
        return $task ? $this->ok($response, $task) : $this->notFound($response);
    }

    private function handleStatusChange(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'task-edit')) {
            return $this->forbidden($response);
        }
        if (empty($body['stato'])) {
            return $this->badRequest($response, 'Campo stato obbligatorio');
        }
        $task = $this->taskService->update($id, $body, $user);
        if ($task) {
            $this->eventService->addEvent('task_stato', $id, $user['usr_id'], "Nuovo stato: {$body['stato']}");
        }
        return $task ? $this->ok($response, $task) : $this->notFound($response);
    }

    private function handleAddNote(int $taskId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['nota'])) {
            return $this->badRequest($response, 'Il testo della nota è obbligatorio');
        }
        $note = $this->taskService->addNote($taskId, $body['nota'], $user);
        $this->eventService->addEvent('task_note', $taskId, $user['usr_id'], $body['nota']);
        return $this->created($response, $note);
    }

    private function handleEditNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id']) || empty($body['nota'])) {
            return $this->badRequest($response, 'note_id e nota sono obbligatori');
        }
        if (!$this->taskService->editNote($parentId, (int)$body['note_id'], $body['nota'], $user)) {
            return $this->forbidden($response, 'Puoi modificare solo le note che hai inserito');
        }
        return $this->ok($response, ['message' => 'Nota aggiornata']);
    }

    private function handleDeleteNote(int $parentId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['note_id'])) {
            return $this->badRequest($response, 'note_id obbligatorio');
        }
        if (!$this->taskService->deleteNote($parentId, (int)$body['note_id'], $user)) {
            return $this->forbidden($response, 'Puoi eliminare solo le note che hai inserito');
        }
        return $this->noContent($response);
    }

    private function handleAddWatcher(int $taskId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['username'])) {
            return $this->badRequest($response, 'username obbligatorio');
        }
        $this->taskService->addWatcher($taskId, $body['username'], $user);
        return $this->ok($response, ['message' => 'Watcher aggiunto']);
    }

    private function handleRemoveWatcher(int $taskId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (empty($body['username'])) {
            return $this->badRequest($response, 'username obbligatorio');
        }
        $this->taskService->removeWatcher($taskId, $body['username'], $user);
        return $this->noContent($response);
    }
}
