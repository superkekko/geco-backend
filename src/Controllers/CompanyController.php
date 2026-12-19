<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\CompanyService;
use Geco\Services\AccessService;
use Geco\Services\InvoiceService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class CompanyController extends BaseController
{
    // Campi di visualizzazione riservati a SuperAdmin (piano di abbonamento):
    // un Admin non deve vederli nella propria company, sono dati di
    // fatturazione verso il gestore SaaS, non di gestione della company.
    private const BILLING_FIELDS = ['importo', 'sconto', 'seats'];

    // Piano di abbonamento SaaS: non modificabile nemmeno dall'Admin standalone
    private const PLAN_FIELDS = ['importo', 'sconto', 'seats', 'spazio', 'bill_type', 'stato'];

    // Unici campi che un Admin (non SuperAdmin) può modificare: le
    // impostazioni fiscali usate per generare le PROPRIE fatture/FatturaPA.
    // Tutto il resto — anagrafica (nome, P.IVA, sede, PEC, ...) e piano di
    // abbonamento (importo/sconto/seats/bill_type/stato) — è deciso e
    // gestito unicamente da SuperAdmin.
    private const FISCAL_FIELDS_EDITABLE_BY_ADMIN = [
        'regime_fiscale', 'lingua', 'valuta', 'iban', 'bic', 'banca', 'tipo_pagamento',
        'cassaprevidenziale', 'aliquotacassa', 'ivacassa',
    ];

    public function __construct(
        private readonly CompanyService $companyService,
        private readonly AccessService  $accessService,
        private readonly InvoiceService $invoiceService,
    ) {}

    // GET /api/companies
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->canDo($user, 'company-read')) {
            return $this->forbidden($response);
        }

        $result = $this->companyService->listForUser($user, $request->getQueryParams());
        if (!$this->accessService->isSuperAdmin($user)) {
            $result['data'] = array_map([$this, 'stripBillingFields'], $result['data']);
        }

        return $this->ok($response, $result);
    }

    // GET /api/companies/{id}
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->canDo($user, 'company-read')) {
            return $this->forbidden($response);
        }
        // Admin (non SuperAdmin) può vedere solo la propria company
        if (!$this->accessService->isSuperAdmin($user) && $id !== (int) $user['company_id']) {
            return $this->forbidden($response);
        }

        $company = $this->companyService->findById($id);
        if (!$company) {
            return $this->notFound($response, 'Company non trovata');
        }
        if (!$this->accessService->isSuperAdmin($user)) {
            $company = $this->stripBillingFields($company);
        }

        return $this->ok($response, $company);
    }

    // POST /api/companies (solo SuperAdmin)
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        if (!$this->accessService->isSuperAdmin($user)) {
            return $this->forbidden($response);
        }

        $body   = $request->getParsedBody() ?? [];
        $errors = $this->companyService->validate($body);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        $result = $this->companyService->create($body, $user);
        if (!$result['success']) {
            return $this->badRequest($response, $result['message']);
        }
        return $this->created($response, $result['data']);
    }

    // PUT /api/companies/{id}
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->isSuperAdmin($user) && $id !== (int) $user['company_id']) {
            return $this->forbidden($response);
        }
        // Solo Admin/SuperAdmin possono modificare i dati company
        if (!$this->accessService->canDo($user, 'company-read')) {
            return $this->forbidden($response);
        }

        $body = $request->getParsedBody() ?? [];

        // Un Admin (non SuperAdmin) può modificare SOLO le impostazioni
        // fiscali — tutto il resto viene scartato qui, non solo in UI, così
        // un body manomesso o un client desincronizzato non bypassano nulla.
        if ($this->accessService->isSuperAdmin($user)) {
            // tutto
        } elseif ($this->accessService->canManagePlatform($user)) {
            // Standalone: l'Admin gestisce anagrafica e impostazioni, ma non esiste un piano di abbonamento
            $body = array_diff_key($body, array_flip(self::PLAN_FIELDS));
        } else {
            $body = array_intersect_key($body, array_flip(self::FISCAL_FIELDS_EDITABLE_BY_ADMIN));
        }

        $errors = $this->companyService->validate($body, isUpdate: true, companyId: $id);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Dati non validi', $errors);
        }

        $company = $this->companyService->update($id, $body, $user);
        if (!$company) {
            return $this->notFound($response, 'Company non trovata');
        }
        if (!$this->accessService->isSuperAdmin($user)) {
            $company = $this->stripBillingFields($company);
        }

        return $this->ok($response, $company);
    }

    // GET /api/companies/{id}/invoices — storico fatture di abbonamento SaaS
    // (sola lettura: niente azioni di modifica qui, quelle restano nel
    // pannello Fatture di SuperAdmin).
    public function invoices(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        if (!$this->accessService->isSuperAdmin($user) && $id !== (int) $user['company_id']) {
            return $this->forbidden($response);
        }

        return $this->ok($response, $this->invoiceService->listSaasInvoicesForCompany($id));
    }

    private function stripBillingFields(array $company): array
    {
        foreach (self::BILLING_FIELDS as $field) {
            unset($company[$field]);
        }
        return $company;
    }
}
