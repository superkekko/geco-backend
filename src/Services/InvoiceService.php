<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\I18n;
use Geco\Support\InvoiceDocType;
use Geco\Support\Pagination;
use MeekroDB;

class InvoiceService
{
    // Sequenza di stati consentita: bozza -> confermata -> inviata -> pagata,
    // con possibilità di annullamento fino a prima del pagamento. Nessun
    // salto in avanti (es. confermata -> pagata) né ritorno indietro.
    private const STATUS_TRANSITIONS = [
        'bozza'      => ['confermata', 'annullata'],
        'confermata' => ['inviata', 'annullata'],
        'inviata'    => ['pagata', 'annullata'],
        'pagata'     => [],
        'annullata'  => [],
    ];

    private const STATUS_LABELS = [
        'bozza'      => 'Bozza',
        'confermata' => 'Confermata',
        'inviata'    => 'Inviata',
        'pagata'     => 'Pagata',
        'annullata'  => 'Annullata',
    ];

    public function __construct(
        private readonly MeekroDB      $db,
        private readonly AccessService $accessService,
    ) {}

    // ---------------------------------------------------------------
    // Lista fatture con imponibile calcolato
    // ---------------------------------------------------------------
    public function listForUser(array $user, array $filters = []): array
    {
        // SuperAdmin gestisce SOLO le fatture di abbonamento SaaS
        // (company_id=0, l'emittente è sempre il gestore della piattaforma)
        // — MAI le fatture che una company emette verso i propri clienti,
        // che sono dati interni alla company esattamente come task/client/
        // dipendenti. Il filtro (opzionale) è per client_id, cioè "quale
        // company sto guardando", non company_id (che per queste fatture è
        // sempre 0). Vedi anche AccessService::canAccessResource() per lo
        // stesso vincolo su show/pdf/xml/cambio stato.
        if ($this->accessService->isSuperAdmin($user)) {
            $where  = 'WHERE i.company_id = 0';
            $params = [];
            if (!empty($filters['client_id'])) {
                $where   .= ' AND i.client_id = %i';
                $params[] = (int) $filters['client_id'];
            }
        } else {
            $ids = $this->accessService->getAccessibleIds(
                $user['usr_id'], $user['group'], $user['company_id'], 'invoice'
            );

            if (empty($ids)) {
                return Pagination::empty($filters);
            }

            $where  = 'WHERE i.id IN %li';
            $params = [$ids];
        }

        if (!empty($filters['status'])) {
            $where   .= ' AND i.status = %s';
            $params[] = $filters['status'];
        } elseif (!empty($filters['exclude_closed'])) {
            // Nasconde annullate e pagate; ignorato se è scelto uno stato specifico
            $where   .= ' AND i.status NOT IN %ls';
            $params[] = ['annullata', 'pagata'];
        }
        if (!empty($filters['tipo_doc'])) {
            $where   .= ' AND i.tipo_doc = %s';
            $params[] = InvoiceDocType::code((string) $filters['tipo_doc']);
        }
        if (!empty($filters['client_id'])) {
            $where   .= ' AND i.client_id = %i';
            $params[] = (int) $filters['client_id'];
        }
        if (!empty($filters['year'])) {
            $where   .= ' AND YEAR(i.data_emissione) = %i';
            $params[] = (int) $filters['year'];
        }
        if (!empty($filters['q'])) {
            $where   .= ' AND (i.numero LIKE %ss OR c.name LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }
        if (!empty($filters['project_id'])) {
            $where   .= ' AND EXISTS (SELECT 1 FROM invoice_detail d2 WHERE d2.invoice_id = i.id AND d2.id_progetto = %i)';
            $params[] = (int) $filters['project_id'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM invoice i
             LEFT JOIN company c ON i.company_id = 0 AND c.id = i.client_id
             $where",
            ...$params
        );

        $rows = $this->db->query(
            "SELECT i.*, c.name AS company_name,
                    COALESCE((SELECT SUM(d.imponibile) FROM invoice_detail d WHERE d.invoice_id = i.id), 0) AS imponibile_totale,
                    COALESCE((SELECT SUM(d.imposta)   FROM invoice_detail d WHERE d.invoice_id = i.id), 0) AS imposta_totale
             FROM invoice i
             -- Per le fatture di abbonamento SaaS (company_id=0) il tenant
             -- fatturato è client_id, non company_id (che qui è sempre 0 e
             -- non corrisponde a nessuna riga company reale). Per le fatture
             -- normali di una company verso i propri clienti questa join non
             -- scatta mai (company_id vi è sempre diverso da 0): client_id lì
             -- punta a un cliente esterno, non a una company.
             LEFT JOIN company c ON i.company_id = 0 AND c.id = i.client_id
             $where
             ORDER BY i.data_emissione DESC, i.numero DESC
             $limitSql",
            ...[...$params, ...$limitParams]
        );

        return ['data' => $rows, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    // ---------------------------------------------------------------
    // Company della fattura — usato dal controller per risolvere il
    // company_id corretto quando chi chiama è SuperAdmin (che non ha
    // necessariamente company_id === company della fattura).
    // ---------------------------------------------------------------
    public function companyIdForInvoice(int $id): ?int
    {
        $companyId = $this->db->queryFirstField('SELECT company_id FROM invoice WHERE id = %i', $id);
        return $companyId !== null ? (int) $companyId : null;
    }

    // ---------------------------------------------------------------
    // Fatture di abbonamento SaaS di UNA company (company_id=0, client_id=
    // quella company) — sola lettura, mostrata nel tab Company della company
    // stessa. Un Admin può vedere solo le proprie: l'autorizzazione (Admin
    // sulla propria company, o SuperAdmin su qualunque) è responsabilità del
    // controller, non di questo metodo.
    // ---------------------------------------------------------------
    public function listSaasInvoicesForCompany(int $companyId): array
    {
        return $this->db->query(
            "SELECT i.*,
                    COALESCE((SELECT SUM(d.imponibile) FROM invoice_detail d WHERE d.invoice_id = i.id), 0) AS imponibile_totale,
                    COALESCE((SELECT SUM(d.imposta)   FROM invoice_detail d WHERE d.invoice_id = i.id), 0) AS imposta_totale
             FROM invoice i
             WHERE i.company_id = 0 AND i.client_id = %i
             ORDER BY i.data_emissione DESC",
            $companyId
        );
    }

    // ---------------------------------------------------------------
    // Dettaglio fattura con righe e totali calcolati
    // ---------------------------------------------------------------
    public function findById(int $id, int $companyId): ?array
    {
        $invoice = $this->db->queryFirstRow(
            "SELECT i.*,
                    CASE WHEN i.for_cassaprevidenziale IS NOT NULL THEN 1 ELSE 0 END AS has_cassa
             FROM invoice i
             WHERE i.id = %i AND i.company_id = %i",
            $id, $companyId
        );

        if (!$invoice) {
            return null;
        }

        $invoice['rows'] = $this->db->query(
            "SELECT d.*,
                    CONCAT(p.codice, ' - ', p.nome, ' - ', c.intestazione) AS desc_commessa,
                    d.id_progetto AS id_progetto
             FROM invoice_detail d
             LEFT JOIN project p ON p.id = d.id_progetto
             LEFT JOIN client  c ON c.id = p.client_id
             WHERE d.invoice_id = %i",
            $id
        );

        $invoice['totals']  = $this->calculateTotals($invoice);
        $invoice['can_edit']   = $invoice['status'] === 'bozza';
        $invoice['can_delete'] = $invoice['status'] === 'bozza';

        return $invoice;
    }

    // ---------------------------------------------------------------
    // Crea nuova fattura con numerazione automatica
    // ---------------------------------------------------------------
    public function create(array $data, array $user): ?array
    {
        $numero = $this->generateNumber($user['company_id']);
        $client = $this->db->queryFirstRow('SELECT * FROM client WHERE id = %i AND company_id = %i', (int)($data['client_id'] ?? 0), (int)$user['company_id']);

        if (!$client) {
            return null;
        }

        // Dati del fornitore (la propria company) — letti dalla config
        $company = $this->db->queryFirstRow('SELECT * FROM company WHERE id = %i', $user['company_id']);

        $row = [
            'numero'          => $numero,
            'descrizione'     => $data['descrizione']    ?? null,
            // Dati fornitore
            'for_intestazione'=> $company['name'] ,
            'for_piva'        => $company['piva'],
            'for_cf'          => $company['cf']           ?? null,
            'for_sede'        => $company['sede'],
            'for_telefono'    => $company['telefono'] ?? '',
            'for_mail'        => $company['reference_mail'],
            'for_pec'         => $company['pec'],
            // Cassa previdenziale opzionale
            'for_cassaprevidenziale' => !empty($data['with_cassa']) ? ($company['cassaprevidenziale'] ?? null) : null,
            'for_aliquotacassa'      => !empty($data['with_cassa']) ? ($company['aliquotacassa'] ?? null) : null,
            'for_ivacassa'           => !empty($data['with_cassa']) ? ($company['ivacassa'] ?? null) : null,
            // Dati cliente (snapshot al momento della creazione)
            'client_id'       => $client['id'],
            'cli_intestazione'=> $client['intestazione'],
            'cli_piva'        => $client['piva'],
            'cli_cf'          => $client['cf'],
            'cli_sede'        => $client['sede'],
            'cli_telefono'    => $client['telefono'] ?: null,
            'cli_mail'        => $client['mail']     ?: null,
            'cli_pec'         => $client['pec'],
            // Dati fattura
            'tipo_doc'        => InvoiceDocType::code((string) $data['tipo_doc']),
            'data_emissione'  => $data['data_emissione'] ?? date('Y-m-d'),
            'data_scadenza'   => $data['data_scadenza'],
            'cond_pagamento'  => $data['cond_pagamento'],
            // Lingua e valuta di emissione: restano quelle della fattura anche se la company le cambia
            'lingua'          => $company['lingua'] ?? 'it',
            'valuta'          => $company['valuta'] ?? 'EUR',
            'status'          => 'bozza',
            'note'            => $data['note']           ?? null,
            'company_id'      => $user['company_id'],
            'utente_ins'      => $user['usr_id'],
            'utente_upd'      => $user['usr_id'],
        ];

        $this->db->insert('invoice', $row);

        return $this->findById((int)$this->db->insertId(), $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Aggiorna testata fattura — solo se in bozza (vedi nota in changeStatus)
    // ---------------------------------------------------------------
    public function update(int $id, array $data, array $user): array
    {
        $invoice = $this->db->queryFirstRow('SELECT * FROM invoice WHERE id = %i', $id);
        if (!$invoice) {
            return ['success' => false, 'message' => 'Fattura non trovata', 'data' => null];
        }
        if ($invoice['status'] !== 'bozza') {
            return ['success' => false, 'message' => 'Solo le fatture in bozza possono essere modificate', 'data' => null];
        }

        $fields = ['utente_upd' => $user['usr_id']];

        // Se cambia il cliente, aggiorna lo snapshot
        if (!empty($data['client_id']) && (int)$data['client_id'] !== (int)$invoice['client_id']) {
            $client = $this->db->queryFirstRow('SELECT * FROM client WHERE id = %i AND company_id = %i', (int)$data['client_id'], (int)$user['company_id']);
            if ($client) {
                $fields += [
                    'client_id'        => $client['id'],
                    'cli_intestazione' => $client['intestazione'],
                    'cli_piva'         => $client['piva'],
                    'cli_cf'           => $client['cf'],
                    'cli_sede'         => $client['sede'],
                    'cli_telefono'     => $client['telefono'] ?: null,
                    'cli_mail'         => $client['mail']     ?: null,
                    'cli_pec'          => $client['pec'],
                ];
            }
        }

        foreach (['descrizione','tipo_doc','data_emissione','data_scadenza','cond_pagamento','note'] as $f) {
            if (array_key_exists($f, $data)) {
                $fields[$f] = $data[$f] ?: null;
            }
        }
        if (!empty($fields['tipo_doc'])) {
            $fields['tipo_doc'] = InvoiceDocType::code((string) $fields['tipo_doc']);
        }

        $this->db->update('invoice', $fields, 'id=%i', $id);

        return ['success' => true, 'message' => 'Fattura aggiornata', 'data' => $this->findById($id, $user['company_id'])];
    }

    // ---------------------------------------------------------------
    // Cambio stato con logica di contabilizzazione
    // ---------------------------------------------------------------
    public function changeStatus(int $id, string $newStatus, array $user): array
    {
        $invoice = $this->db->queryFirstRow('SELECT * FROM invoice WHERE id = %i', $id);

        if (!$invoice) {
            return ['success' => false, 'message' => 'Fattura non trovata', 'data' => null];
        }

        $current = $invoice['status'];
        $allowed = self::STATUS_TRANSITIONS[$current] ?? [];

        // Una volta uscita dalla bozza la fattura è "chiusa" fiscalmente:
        // numero e importi restano quelli emessi. La sequenza è lineare
        // (bozza -> confermata -> inviata -> pagata, con annullamento
        // possibile fino a prima del pagamento) e non ammette salti né
        // ritorni indietro — vedi STATUS_TRANSITIONS.
        if (!in_array($newStatus, $allowed, true)) {
            // Gli stati nei messaggi seguono la lingua della richiesta
            $currentLabel = I18n::t(self::STATUS_LABELS[$current] ?? $current);
            if (empty($allowed)) {
                $message = I18n::t("La fattura in stato '{s}' non può più cambiare stato", ['s' => $currentLabel]);
            } else {
                $nextLabels = array_map(fn($s) => I18n::t(self::STATUS_LABELS[$s] ?? $s), $allowed);
                $message = I18n::t("Da '{a}' si può passare solo a: {b}", ['a' => $currentLabel, 'b' => implode(', ', $nextLabels)]);
            }
            return ['success' => false, 'message' => $message, 'data' => null];
        }

        $this->db->update('invoice', [
            'status'     => $newStatus,
            'utente_upd' => $user['usr_id'],
        ], 'id=%i', $id);

        // Alla conferma, registra i ricavi su project_avanzamento
        if ($newStatus === 'confermata') {
            $this->bookRevenueOnProjects($invoice, $user);
        }

        // Annullando la fattura i ricavi contabilizzati sui progetti vengono tolti
        if ($newStatus === 'annullata') {
            $this->db->delete('project_avanzamento', "id_invoice = %i AND tipologia = 'fatture'", $id);
        }

        return ['success' => true, 'message' => I18n::t("Stato aggiornato a '{s}'", ['s' => I18n::t(self::STATUS_LABELS[$newStatus] ?? $newStatus)]), 'data' => $this->findById($id, (int) $invoice['company_id'])];
    }

    // ---------------------------------------------------------------
    // Elimina fattura (solo se in bozza)
    // ---------------------------------------------------------------
    public function delete(int $id, int $companyId): array
    {
        $invoice = $this->db->queryFirstRow('SELECT * FROM invoice WHERE id = %i AND company_id = %i', $id, $companyId);

        if (!$invoice) {
            return ['success' => false, 'message' => 'Fattura non trovata'];
        }
        if ($invoice['status'] !== 'bozza') {
            return ['success' => false, 'message' => 'Solo le fatture in bozza possono essere eliminate'];
        }

        $this->db->delete('invoice_detail', 'invoice_id=%i', $id);
        $this->db->delete('invoice', 'id=%i', $id);

        return ['success' => true, 'message' => 'Fattura eliminata'];
    }

    // ---------------------------------------------------------------
    // Righe fattura — solo se la fattura è in bozza
    // ---------------------------------------------------------------
    public function addRow(int $invoiceId, array $data, array $user): array
    {
        $invoice = $this->db->queryFirstRow('SELECT status, client_id, company_id FROM invoice WHERE id = %i AND company_id = %i', $invoiceId, $user['company_id']);
        if (!$invoice) {
            return ['success' => false, 'message' => 'Fattura non trovata', 'data' => null];
        }
        if ($invoice['status'] !== 'bozza') {
            return ['success' => false, 'message' => 'Solo le fatture in bozza possono essere modificate', 'data' => null];
        }
        if (!$this->projectBelongsToInvoice($this->nullableInt($data['id_progetto'] ?? null), $invoice)) {
            return ['success' => false, 'message' => 'Il progetto non appartiene al cliente della fattura', 'data' => null];
        }

        $this->db->insert('invoice_detail', [
            'invoice_id'      => $invoiceId,
            'id_progetto'     => $this->nullableInt($data['id_progetto'] ?? null),
            'codice'          => $data['codice']          ?? null,
            'descrizione'     => $data['descrizione'],
            'quantita'        => $this->nullableFloat($data['quantita']      ?? null),
            'importo_unitario'=> $this->nullableFloat($data['importo_unitario'] ?? null),
            'aliquota_iva'    => $data['aliquota_iva']    ?? 0,
            'imponibile'      => $this->toFloat($data['imponibile']  ?? 0),
            'imposta'         => $this->toFloat($data['imposta']     ?? 0),
            'sconto'          => $this->toFloat($data['sconto']      ?? 0),
            'utente_ins'      => $user['usr_id'],
            'utente_upd'      => $user['usr_id'],
        ]);

        return ['success' => true, 'message' => 'Riga aggiunta', 'data' => $this->findById($invoiceId, $user['company_id'])];
    }

    public function editRow(int $rowId, array $data, array $user): array
    {
        $row = $this->db->queryFirstRow('SELECT d.* FROM invoice_detail d JOIN invoice i ON i.id = d.invoice_id WHERE d.id = %i AND i.company_id = %i', $rowId, $user['company_id']);
        if (!$row) {
            return ['success' => false, 'message' => 'Riga non trovata', 'data' => null];
        }

        $invoice = $this->db->queryFirstRow('SELECT status, client_id, company_id FROM invoice WHERE id = %i', $row['invoice_id']);
        if (!$invoice || $invoice['status'] !== 'bozza') {
            return ['success' => false, 'message' => 'Solo le fatture in bozza possono essere modificate', 'data' => null];
        }
        $projectId = array_key_exists('id_progetto', $data) ? $this->nullableInt($data['id_progetto']) : $this->nullableInt($row['id_progetto']);
        if (array_key_exists('id_progetto', $data) && !$this->projectBelongsToInvoice($projectId, $invoice)) {
            return ['success' => false, 'message' => 'Il progetto non appartiene al cliente della fattura', 'data' => null];
        }

        $this->db->update('invoice_detail', [
            'id_progetto'     => $projectId,
            'codice'          => $data['codice']             ?? $row['codice'],
            'descrizione'     => $data['descrizione']        ?? $row['descrizione'],
            'quantita'        => $data['quantita']         ?? $row['quantita'],
            'importo_unitario'=> $data['importo_unitario'] ?? $row['importo_unitario'],
            'aliquota_iva'    => $data['aliquota_iva']       ?? $row['aliquota_iva'],
            'imponibile'      => $this->toFloat($data['imponibile']  ?? $row['imponibile']),
            'imposta'         => $this->toFloat($data['imposta']     ?? $row['imposta']),
            'sconto'          => $this->toFloat($data['sconto']      ?? $row['sconto']),
            'utente_upd'      => $user['usr_id'],
        ], 'id=%i', $rowId);

        return ['success' => true, 'message' => 'Riga aggiornata', 'data' => $this->findById((int) $row['invoice_id'], (int) $user['company_id'])];
    }

    public function deleteRow(int $rowId, array $user): array
    {
        $row = $this->db->queryFirstRow('SELECT d.* FROM invoice_detail d JOIN invoice i ON i.id = d.invoice_id WHERE d.id = %i AND i.company_id = %i', $rowId, $user['company_id']);
        if (!$row) {
            return ['success' => false, 'message' => 'Riga non trovata', 'data' => null];
        }
        $invoiceId = (int) $row['invoice_id'];
        $invoice   = $this->db->queryFirstRow('SELECT status, company_id FROM invoice WHERE id = %i AND company_id = %i', $invoiceId, $user['company_id']);
        if (!$invoice || $invoice['status'] !== 'bozza') {
            return ['success' => false, 'message' => 'Solo le fatture in bozza possono essere modificate', 'data' => null];
        }

        $this->db->delete('invoice_detail', 'id=%i', $rowId);

        return ['success' => true, 'message' => 'Riga eliminata', 'data' => $this->findById($invoiceId, (int) $invoice['company_id'])];
    }

    /**
     * Una riga può essere collegata solo a un progetto del cliente della fattura
     * (e della stessa company). Nessun progetto = sempre valido.
     */
    private function projectBelongsToInvoice(?int $projectId, array $invoice): bool
    {
        if ($projectId === null) {
            return true;
        }
        return (bool) $this->db->queryFirstField(
            'SELECT id FROM project WHERE id = %i AND client_id = %i AND company_id = %i',
            $projectId, $invoice['client_id'], $invoice['company_id']
        );
    }

    // ---------------------------------------------------------------
    // Validazione
    // ---------------------------------------------------------------
    public function validate(array $data, bool $isUpdate = false): array
    {
        $errors = [];

        if (!$isUpdate) {
            if (empty($data['client_id'])) {
                $errors[] = 'Il cliente è obbligatorio';
            }
            if (empty($data['data_emissione'])) {
                $errors[] = 'La data di emissione è obbligatoria';
            }
            if (empty($data['tipo_doc'])) {
                $errors[] = 'Il tipo documento è obbligatorio';
            }
            if (empty($data['data_scadenza'])) {
                $errors[] = 'La data di scadenza è obbligatoria';
            }
            if (empty($data['cond_pagamento'])) {
                $errors[] = 'La condizione di pagamento è obbligatoria';
            }
        }

        if (!empty($data['data_emissione']) && !strtotime($data['data_emissione'])) {
            $errors[] = 'Data di emissione non valida';
        }
        if (!empty($data['data_scadenza']) && !strtotime($data['data_scadenza'])) {
            $errors[] = 'Data di scadenza non valida';
        }

        return $errors;
    }

    public function validateRow(array $data): array
    {
        $errors = [];
        if (empty($data['id_progetto'])) {
            $errors[] = 'La commessa/progetto è obbligatoria';
        }
        if (empty($data['descrizione'])) {
            $errors[] = 'La descrizione della riga è obbligatoria';
        }
        if (!isset($data['imponibile']) || !is_numeric(str_replace(',', '.', (string)$data['imponibile']))) {
            $errors[] = 'L\'imponibile deve essere un numero';
        }
        return $errors;
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------

    private function generateNumber(int $companyId): string
    {
        $year = date('Y');
        $last = (int) $this->db->queryFirstField(
            "SELECT MAX(CAST(SUBSTR(numero, 6, 4) AS UNSIGNED))
             FROM invoice
             WHERE SUBSTR(numero, 1, 4) = %s AND company_id = %i",
            $year, $companyId
        );
        return $year . '-' . str_pad((string)($last + 1), 4, '0', STR_PAD_LEFT);
    }

    private function calculateTotals(array $invoice): array
    {
        $imponibile = 0.0;
        $sconto     = 0.0;
        $imposta    = 0.0;

        foreach ($invoice['rows'] as $row) {
            $imponibile += (float)($row['imponibile'] ?? 0);
            $sconto     += (float)($row['sconto']     ?? 0);
            $imposta    += (float)($row['imposta']    ?? 0);
        }

        // Cassa previdenziale (es. 4% sull'imponibile netto)
        $imponibile_cassa = 0.0;
        $imposta_cassa    = 0.0;
        if (!empty($invoice['for_cassaprevidenziale'])) {
            $imponibile_cassa = ($imponibile - $sconto) * ((float)$invoice['for_aliquotacassa'] / 100);
            $imposta_cassa    = $imponibile_cassa * ((float)$invoice['for_ivacassa'] / 100);
        }

        return [
            'imponibile'       => round($imponibile, 2),
            'sconto'           => round($sconto, 2),
            'imponibile_cassa' => round($imponibile_cassa, 2),
            'imposta'          => round($imposta + $imposta_cassa, 2),
            'totale'           => round($imponibile - $sconto + $imponibile_cassa + $imposta + $imposta_cassa, 2),
        ];
    }

    private function bookRevenueOnProjects(array $invoice, array $user): void
    {
        $rows       = $this->db->query('SELECT * FROM invoice_detail WHERE invoice_id = %i', $invoice['id']);

        foreach ($rows as $row) {
            if (empty($row['id_progetto'])) {
                continue;
            }

            $isPositive = InvoiceDocType::isPositive((string) $invoice['tipo_doc']);
            $importo    = $isPositive
                ? ((float) $row['imponibile'] + (float) ($row['sconto'] ?? 0))   // sconto è negativo in DB
                : -abs((float) $row['imponibile']);

            $this->db->insert('project_avanzamento', [
                'id_progetto' => $row['id_progetto'],
                'codice'      => $row['codice'],
                'voce'        => $row['descrizione'],
                'tipologia'   => 'fatture',
                'id_invoice'  => $invoice['id'],
                'data'        => $invoice['data_scadenza'] ?? $invoice['data_emissione'],
                'importo'     => round($importo, 4),
                'utente_ins'  => $user['usr_id'],
                'utente_upd'  => $user['usr_id'],
            ]);
        }
    }

    private function nullableInt(mixed $v): ?int
    {
        return ($v === null || $v === '' || $v === '0' || $v === 0) ? null : (int)$v;
    }

    private function nullableFloat(mixed $v): ?float
    {
        return ($v === null || $v === '') ? null : $this->toFloat($v);
    }

    private function toFloat(mixed $v): float
    {
        return (float) str_replace(',', '.', (string)$v);
    }
}