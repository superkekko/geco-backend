<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\UserService;
use Geco\Services\AccessService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class UserController extends BaseController
{
    public function __construct(
        private readonly UserService   $userService,
        private readonly AccessService $accessService,
    ) {}

    // GET /api/users
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);

        if (!$this->accessService->canDo($user, 'user-view')) {
            return $this->forbidden($response);
        }

        $list = $this->userService->listForUser($user, $request->getQueryParams());

        // Aggiunge info sui seat disponibili
        $hasSeat = $this->userService->hasSeatAvailable($user);

        return $this->ok($response, [
            'data'          => $list['data'],
            'meta'          => $list['meta'],
            'available_seat'=> $hasSeat,
        ]);
    }

    // GET /api/users/me — deve stare prima di /{id} nel routing
    public function me(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $profile = $this->userService->me($user['usr_id']);

        if ($profile) {
            $profile['standalone'] = \Geco\Support\Standalone::enabled(); // il frontend nasconde i flussi SaaS
            $profile['can_manage_platform'] = $this->accessService->canManagePlatform($user);
        }

        return $profile
            ? $this->ok($response, $profile)
            : $this->notFound($response, 'Utente non trovato');
    }

    // POST /api/users
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);

        if (!$this->accessService->canDo($user, 'user-add')) {
            return $this->forbidden($response);
        }

        $body   = $request->getParsedBody() ?? [];
        $errors = $this->userService->validate($body);

        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        $result = $this->userService->create($body, $user);

        return $result['success']
            ? $this->created($response, $result['data'])
            : $this->badRequest($response, $result['message']);
    }

    // PUT /api/users/{id}
    // Gestisce: aggiornamento admin, profilo personale (me via action)
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $id     = (int) $args['id'];
        $body   = $request->getParsedBody() ?? [];
        $action = $body['action'] ?? 'user';

        // Aggiornamento profilo personale — chiunque può aggiornare se stesso
        $selfRecord = $this->userService->findById($id, $user['company_id']);
        $isSelf     = $selfRecord && $selfRecord['usr_id'] === $user['usr_id'];

        if ($action === 'me') {
            if (!$isSelf) {
                return $this->forbidden($response);
            }
            $result = $this->userService->updateMe($user['usr_id'], $body);
            return $result['success']
                ? $this->ok($response, $result['data'])
                : $this->badRequest($response, $result['message']);
        }

        // Aggiornamento admin
        if (!$this->accessService->canDo($user, 'user-edit')) {
            return $this->forbidden($response);
        }

        $errors = $this->userService->validate($body, isUpdate: true);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        $result = $this->userService->update($id, $body, $user);

        return $result['success']
            ? $this->ok($response, $result['data'])
            : $this->badRequest($response, $result['message']);
    }

    // DELETE /api/users/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canDo($user, 'user-delete')) {
            return $this->forbidden($response);
        }

        $result = $this->userService->delete($id, $user);

        return $result['success']
            ? $this->noContent($response)
            : $this->badRequest($response, $result['message']);
    }

    // ---------------------------------------------------------------
    // "Il mio profilo" — Studi/Certificazioni/Competenze e avatar.
    // Sempre e solo sul proprio utente (usr_id dal JWT), nessun parametro
    // {id} in URL.
    // ---------------------------------------------------------------

    // GET /api/users/me/skills
    public function skills(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        return $this->ok($response, $this->userService->mySkills($user['usr_id']));
    }

    // POST /api/users/me/skills  (body: tipologia, nome, ...)
    public function storeSkill(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        $body = $request->getParsedBody() ?? [];
        $tipologia = (string) ($body['tipologia'] ?? '');

        if (empty($body['nome'])) {
            return $this->badRequest($response, 'Il nome è obbligatorio');
        }

        $result = $this->userService->createSkill($user['usr_id'], $tipologia, $body);

        return $result['success']
            ? $this->created($response, $result['data'])
            : $this->badRequest($response, $result['message']);
    }

    // PUT /api/users/me/skills/{id}
    public function updateSkill(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];
        $body = $request->getParsedBody() ?? [];
        $tipologia = (string) ($body['tipologia'] ?? '');

        if (empty($body['nome'])) {
            return $this->badRequest($response, 'Il nome è obbligatorio');
        }

        $result = $this->userService->updateSkill($user['usr_id'], $id, $tipologia, $body);

        return $result['success']
            ? $this->ok($response, $result['data'])
            : $this->badRequest($response, $result['message']);
    }

    // DELETE /api/users/me/skills/{id}
    public function destroySkill(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        $result = $this->userService->deleteSkill($user['usr_id'], $id);

        return $result['success']
            ? $this->ok($response, $result['data'])
            : $this->badRequest($response, $result['message']);
    }

    // POST /api/users/me/avatar  (multipart: avatar)
    public function uploadAvatar(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user  = $this->currentUser($request);
        $files = $request->getUploadedFiles();
        $file  = $files['avatar'] ?? null;

        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return $this->badRequest($response, 'Nessuna immagine inviata (campo "avatar")');
        }

        $result = $this->userService->updateAvatar($user['usr_id'], $file);

        return $result['success']
            ? $this->ok($response, $result['data'])
            : $this->badRequest($response, $result['message']);
    }
}
