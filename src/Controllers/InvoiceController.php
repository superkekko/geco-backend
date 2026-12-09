<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\InvoiceService;
use Geco\Services\InvoicePdfService;
use Geco\Services\InvoiceXmlService;
use Geco\Services\AccessService;
use Geco\Services\EventService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class InvoiceController extends BaseController
{
    public function __construct(
        private readonly InvoiceService    $invoiceService,
        private readonly AccessService     $accessService,
        private readonly InvoicePdfService $invoicePdfService,
        private readonly InvoiceXmlService $invoiceXmlService,
        private readonly EventService      $eventService,
    ) {}

    // GET /api/invoices — SuperAdmin vede le fatture del SaaS.
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        $list = $this->invoiceService->listForUser($user, $request->getQueryParams());
        return $this->ok($response, $list);
    }

    // GET /api/invoices/{id}
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessResource($user, $id, 'invoice')) {
            return $this->forbidden($response);
        }

        $companyId = $this->accessService->isSuperAdmin($user)
            ? ($this->invoiceService->companyIdForInvoice($id) ?? $user['company_id'])
            : $user['company_id'];

        $invoice = $this->invoiceService->findById($id, $companyId);
        return $invoice ? $this->ok($response, $invoice) : $this->notFound($response, 'Fattura non trovata');
    }

    // POST /api/invoices
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);

        if (!$this->accessService->canDo($user, 'invoice-add')) {
            return $this->forbidden($response);
        }

        $body   = $request->getParsedBody() ?? [];
        $errors = $this->invoiceService->validate($body);

        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        if (!$this->accessService->referencesInCompany($user, $body, ['client_id' => 'client', 'id_progetto' => 'project'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }

        $invoice = $this->invoiceService->create($body, $user);

        if ($invoice) {
            $this->eventService->addEvent('invoice_add', (int)$invoice['id'], $user['usr_id']);
        }

        return $invoice
            ? $this->created($response, $invoice)
            : $this->badRequest($response, 'Cliente non trovato');
    }

    // PUT /api/invoices/{id}
    // Azioni: invoice (testata), stato, add-row, edit-row, delete-row
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user   = $this->currentUser($request);
        $id     = (int) $args['id'];
        $body   = $request->getParsedBody() ?? [];
        $action = $body['action'] ?? 'invoice';

        if (!$this->accessService->canAccessResource($user, $id, 'invoice')) {
            return $this->forbidden($response);
        }

        if (in_array($action, ['invoice', 'add-row', 'edit-row'], true)
            && !$this->accessService->referencesInCompany($user, $body, ['client_id' => 'client', 'id_progetto' => 'project'])) {
            return $this->badRequest($response, 'Riferimento a un elemento non valido');
        }

        return match ($action) {
            'invoice'    => $this->handleUpdate($id, $body, $user, $response),
            'stato'      => $this->handleStatusChange($id, $body, $user, $response),
            'add-row'    => $this->handleAddRow($id, $body, $user, $response),
            'edit-row'   => $this->handleEditRow($body, $user, $response),
            'delete-row' => $this->handleDeleteRow($body, $user, $response),
            default      => $this->badRequest($response, "Azione '$action' non riconosciuta"),
        };
    }

    // DELETE /api/invoices/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canDo($user, 'invoice-delete')) {
            return $this->forbidden($response);
        }

        $result = $this->invoiceService->delete($id, $user['company_id']);

        return $result['success']
            ? $this->noContent($response)
            : $this->badRequest($response, $result['message']);
    }

    // ---------------------------------------------------------------
    // Handlers privati
    // ---------------------------------------------------------------

    private function handleUpdate(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'invoice-edit')) {
            return $this->forbidden($response);
        }

        $errors = $this->invoiceService->validate($body, isUpdate: true);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        $result = $this->invoiceService->update($id, $body, $user);
        return $result['success'] ? $this->ok($response, $result['data']) : $this->badRequest($response, $result['message']);
    }

    private function handleStatusChange(int $id, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        // La conferma richiede permesso superadmin
        $newStatus = $body['status'] ?? '';
        $isSuperAction = in_array($newStatus, ['confermata', 'annullata'], true);

        if ($isSuperAction && !$this->accessService->canDo($user, 'invoice-superadmin')) {
            return $this->forbidden($response);
        }

        if (!$this->accessService->canDo($user, 'invoice-edit')) {
            return $this->forbidden($response);
        }

        if (empty($newStatus)) {
            return $this->badRequest($response, 'Campo status obbligatorio');
        }

        $result = $this->invoiceService->changeStatus($id, $newStatus, $user);

        if ($result['success']) {
            $this->eventService->addEvent('invoice_stato', $id, $user['usr_id'], "Nuovo stato: {$newStatus}");
        }

        return $result['success']
            ? $this->ok($response, $result['data'])
            : $this->badRequest($response, $result['message']);
    }

    private function handleAddRow(int $invoiceId, array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'invoice-edit')) {
            return $this->forbidden($response);
        }

        $errors = $this->invoiceService->validateRow($body);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati riga non validi', $errors);
        }

        $result = $this->invoiceService->addRow($invoiceId, $body, $user);
        return $result['success'] ? $this->ok($response, $result['data']) : $this->badRequest($response, $result['message']);
    }

    private function handleEditRow(array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'invoice-edit')) {
            return $this->forbidden($response);
        }

        if (empty($body['row_id'])) {
            return $this->badRequest($response, 'row_id obbligatorio');
        }

        $errors = $this->invoiceService->validateRow($body);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati riga non validi', $errors);
        }

        $result = $this->invoiceService->editRow((int)$body['row_id'], $body, $user);
        return $result['success'] ? $this->ok($response, $result['data']) : $this->badRequest($response, $result['message']);
    }

    private function handleDeleteRow(array $body, array $user, ResponseInterface $response): ResponseInterface
    {
        if (!$this->accessService->canDo($user, 'invoice-edit')) {
            return $this->forbidden($response);
        }

        if (empty($body['row_id'])) {
            return $this->badRequest($response, 'row_id obbligatorio');
        }

        $result = $this->invoiceService->deleteRow((int)$body['row_id'], $user);
        return $result['success'] ? $this->ok($response, $result['data']) : $this->badRequest($response, $result['message']);
    }

    // GET /api/invoices/{id}/pdf
    public function pdf(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessResource($user, $id, 'invoice')) {
            return $this->forbidden($response);
        }

        $companyId = $this->accessService->isSuperAdmin($user)
            ? ($this->invoiceService->companyIdForInvoice($id) ?? $user['company_id'])
            : $user['company_id'];

        $pdf = $this->invoicePdfService->generate($id, $companyId);
        if ($pdf === null) {
            return $this->notFound($response, 'Fattura non trovata');
        }

        $filename = $this->invoicePdfService->filename($id, $companyId);
        $response->getBody()->write($pdf);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', "attachment; filename=\"{$filename}\"")
            ->withHeader('Content-Length', (string) strlen($pdf));
    }

    // GET /api/invoices/{id}/xml
    public function xml(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canAccessResource($user, $id, 'invoice')) {
            return $this->forbidden($response);
        }

        $companyId = $this->accessService->isSuperAdmin($user)
            ? ($this->invoiceService->companyIdForInvoice($id) ?? $user['company_id'])
            : $user['company_id'];

        if (!$this->invoiceXmlService->isAvailable($id, (int) $companyId)) {
            return $this->badRequest($response, 'La fattura elettronica (XML SDI) è disponibile solo per le company in lingua italiana');
        }

        $xml = $this->invoiceXmlService->generate($id, $companyId);
        if ($xml === null) {
            return $this->notFound($response, 'Fattura non trovata');
        }

        $filename = $this->invoiceXmlService->filename($id, $companyId);
        $response->getBody()->write($xml);
        return $response
            ->withHeader('Content-Type', 'text/xml; charset=UTF-8')
            ->withHeader('Content-Disposition', "attachment; filename=\"{$filename}\"")
            ->withHeader('Content-Length', (string) strlen($xml));
    }
}
