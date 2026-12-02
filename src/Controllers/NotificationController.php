<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\EventService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Centro notifiche in-app. Legge dalla tabella `events`, popolata da
 * EventService::addEvent() e usata anche per il digest email, e ne espone
 * lo stato letto/non letto (vedi EventService::listForUser/markRead/markAllRead).
 */
class NotificationController extends BaseController
{
    public function __construct(
        private readonly EventService $eventService,
    ) {}

    // GET /api/notifications
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user  = $this->currentUser($request);
        $limit = (int) $this->queryParam($request, 'limit', 100);

        return $this->ok($response, $this->eventService->listForUser($user['usr_id'], $limit));
    }

    // GET /api/notifications/unread-count
    public function unreadCount(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        return $this->ok($response, ['unread' => $this->eventService->unreadCount($user['usr_id'])]);
    }

    // POST /api/notifications/{id}/read
    public function markRead(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $ok   = $this->eventService->markRead($user['usr_id'], (int) $args['id']);

        return $ok ? $this->noContent($response) : $this->notFound($response, 'Notifica non trovata');
    }

    // POST /api/notifications/read-all
    public function markAllRead(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        $count = $this->eventService->markAllRead($user['usr_id']);

        return $this->ok($response, ['marked' => $count]);
    }
}
