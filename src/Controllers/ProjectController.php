<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\ProjectService;
use Geco\Services\ProjectForecastService;
use Geco\Services\AccessService;
use Geco\Services\EventService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class ProjectController extends BaseController
{
    public function __construct(
        private readonly ProjectService         $projectService,
        private readonly ProjectForecastService $projectForecastService,
        private readonly AccessService          $accessService,
        private readonly EventService           $eventService,
    ) {}

    // GET /api/projects
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user    = $this->currentUser($request);
        $filters = $request->getQueryParams();

        $projects = $this->projectService->listForUser(
            userId:    $user['usr_id'],
            group:     $user['group'],
            companyId: $user['company_id'],
            filters:   $filters,
        );

        return $this->ok($response, $projects);
    }

    // GET /api/projects/{id}
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessProject($user, $id)) {
            return $this->forbidden($response);
        }

        $project = $this->projectService->findById($id, $user['company_id']);

        if (!$project) {
            return $this->notFound($response, 'Progetto non trovato');
        }

        return $this->ok($response, $project);
    }

    // POST /api/projects
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);

        if (!$this->accessService->canDo($user, 'prj-add')) {
            return $this->forbidden($response);
        }

        $body   = $request->getParsedBody() ?? [];
        $errors = $this->projectService->validate($body);

        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        if (!$this->accessService->referencesInCompany($user, $body, ['client_id' => 'client'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }

        $project = $this->projectService->create($body, $user);
        $this->eventService->addEvent('project_add', (int)$project['id'], $user['usr_id']);

        return $this->created($response, $project);
    }

    // PUT /api/projects/{id}
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessProject($user, $id)) {
            return $this->forbidden($response);
        }

        $body   = $request->getParsedBody() ?? [];
        $errors = $this->projectService->validate($body, isUpdate: true);

        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        if (!$this->accessService->referencesInCompany($user, $body, ['client_id' => 'client'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }

        $project = $this->projectService->update($id, $body, $user);

        if ($project && !empty($body['stato'])) {
            $this->eventService->addEvent('project_stato', $id, $user['usr_id'], "Nuovo stato: {$body['stato']}");
        }

        return $this->ok($response, $project);
    }

    // DELETE /api/projects/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canDo($user, 'prj-delete')) {
            return $this->forbidden($response);
        }

        $this->projectService->delete($id, $user['company_id']);

        return $this->noContent($response);
    }

    // GET /api/projects/{id}/economics
    public function economics(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessProject($user, $id)) {
            return $this->forbidden($response);
        }

        $data = $this->projectService->getEconomics($id, $user['company_id']);

        return $this->ok($response, $data);
    }

    // GET /api/projects/{id}/forecast — elenco costi/ricavi previsionali
    public function forecastIndex(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessProject($user, $id)) {
            return $this->forbidden($response);
        }

        return $this->ok($response, $this->projectForecastService->listForProject($id));
    }

    // POST /api/projects/{id}/forecast — nuova voce previsionale (costo o ricavo futuro)
    public function forecastStore(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessProject($user, $id) || !$this->accessService->canDo($user, 'prj-edit')) {
            return $this->forbidden($response);
        }

        $body   = $request->getParsedBody() ?? [];
        $errors = $this->projectForecastService->validate($body);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        return $this->created($response, $this->projectForecastService->create($id, $body, $user));
    }

    // DELETE /api/projects/{id}/forecast/{forecastId}
    public function forecastDestroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user        = $this->currentUser($request);
        $id          = (int) $args['id'];
        $forecastId  = (int) $args['forecastId'];

        if (!$this->accessService->canAccessProject($user, $id) || !$this->accessService->canDo($user, 'prj-edit')) {
            return $this->forbidden($response);
        }

        return $this->ok($response, $this->projectForecastService->delete($forecastId, $id));
    }
}