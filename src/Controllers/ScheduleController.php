<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\ScheduleService;
use Geco\Services\AccessService;
use Geco\Services\EventService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class ScheduleController extends BaseController
{
    public function __construct(
        private readonly ScheduleService $scheduleService,
        private readonly AccessService   $accessService,
        private readonly EventService    $eventService,
    ) {}

    // GET /api/schedule
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        return $this->ok($response, $this->scheduleService->viewForUser($user));
    }

    // POST /api/schedule
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'schedule-add')) {
            return $this->forbidden($response);
        }
        $body   = $request->getParsedBody() ?? [];
        $errors = $this->scheduleService->validate($body);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }
        if (!$this->accessService->referencesInCompany($user, $body, ['project' => 'project'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }
        $schedule = $this->scheduleService->create($body, $user);
        $this->eventService->addEvent('schedule_add', (int)$schedule['id'], $user['usr_id']);
        return $this->created($response, $schedule);
    }

    // PUT /api/schedule/{id}
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessResource($user, $id, 'schedule')) {
            return $this->forbidden($response);
        }
        if (!$this->accessService->canDo($user, 'schedule-edit')) {
            return $this->forbidden($response);
        }

        $body   = $request->getParsedBody() ?? [];
        $errors = $this->scheduleService->validate($body, isUpdate: true);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        if (!$this->accessService->referencesInCompany($user, $body, ['project' => 'project'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }
        $schedule = $this->scheduleService->update($id, $body, $user);
        return $schedule ? $this->ok($response, $schedule) : $this->notFound($response);
    }

    // DELETE /api/schedule/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessResource($user, $id, 'schedule')) {
            return $this->forbidden($response);
        }
        if (!$this->accessService->canDo($user, 'schedule-delete')) {
            return $this->forbidden($response);
        }

        $this->scheduleService->delete($id);
        return $this->noContent($response);
    }
}
