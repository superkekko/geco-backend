<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\Pagination;
use MeekroDB;

/**
 * Gestisce le aziende (tenant) di GECO.
 * Operazioni riservate a SuperAdmin (vede tutte le company) e Admin (vede la propria).
 *
 * La configurazione per-tenant (valuta, profilo, ecc.) è salvata direttamente
 * sulla riga `company`.
 */
class CompanyService
{
    // Stati aziendali di default (allineati al vecchio config di sistema)
    private const STATUS_LIST = ['In prova', 'Attiva', 'Sospesa', 'Cessata'];

    public function __construct(
        private readonly MeekroDB    $db,
        private readonly MailService $mailService,
        private readonly array       $settings = [],
        private readonly ?StatusService $statusService = null,
    ) {}

    // ---------------------------------------------------------------
    // Lista company visibili all'utente (SuperAdmin: tutte, Admin: la propria)
    // ---------------------------------------------------------------
    public function listForUser(array $user, array $filters = []): array
    {
        $groups = array_map('trim', explode(',', $user['group'] ?? ''));
        $isSuperAdmin = in_array('SuperAdmin', $groups, true);

        $where  = $isSuperAdmin ? 'WHERE 1=1' : 'WHERE c.id = %i';
        $params = $isSuperAdmin ? [] : [$user['company_id']];

        if (!empty($filters['q'])) {
            $where   .= ' AND (c.name LIKE %ss OR c.piva LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField("SELECT COUNT(*) FROM company c $where", ...$params);

        $companies = $this->db->query(
            "SELECT c.*,
                    (SELECT COUNT(u.id) FROM user u
                     WHERE u.company_id = c.id AND u.gruppo <> %s AND u.valid = %i) AS occupied_seats
             FROM company c
             $where
             ORDER BY c.name ASC
             $limitSql",
            'Admin', 1, ...$params, ...$limitParams
        );

        return ['data' => $companies, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    // ---------------------------------------------------------------
    // Dettaglio company
    // ---------------------------------------------------------------
    public function findById(int $id): ?array
    {
        $company = $this->db->queryFirstRow('SELECT * FROM company WHERE id = %i', $id);
        if (!$company) {
            return null;
        }

        $company['occupied_seats'] = (int) $this->db->queryFirstField(
            "SELECT COUNT(id) FROM user WHERE company_id = %i AND gruppo <> %s AND valid = %i",
            $id, 'Admin', 1
        );

        return $company;
    }

    // ---------------------------------------------------------------
    // Crea una nuova company (SuperAdmin) con utente Admin iniziale
    // e prima fattura di abbonamento.
    // ---------------------------------------------------------------
    /** Lingue/profili e valute ammessi. Le company 'it' fatturano solo in EUR (SDI). */
    public const LANGUAGES  = ['it', 'en'];
    public const CURRENCIES = ['EUR', 'USD'];

    public function create(array $data, array $user): array
    {
        // Standalone: una sola company (quella creata da bin/seed-first-admin.php)
        if (\Geco\Support\Standalone::enabled() && (int) $this->db->queryFirstField('SELECT COUNT(*) FROM company') > 0) {
            return ['success' => false, 'message' => 'In modalità standalone esiste una sola company', 'data' => null];
        }

        // L'utente amministratore indicato non deve già esistere
        $dup = $this->db->queryFirstField('SELECT COUNT(1) FROM user WHERE usr_id = %s', $data['reference_user']);
        if ($dup > 0) {
            return ['success' => false, 'message' => "Username '{$data['reference_user']}' già in uso", 'data' => null];
        }

        $this->db->startTransaction();
        try {
            $this->db->insert('company', [
                'name'           => trim($data['name']),
                'piva'           => trim($data['piva'] ?? ''),
                'cf'             => $this->nullableStr($data['cf'] ?? null),
                'pec'            => trim($data['pec'] ?? ''),
                'telefono'       => $this->nullableStr($data['telefono'] ?? null),
                'sede'           => $data['sede'] ?? null,
                'nazione'        => $data['nazione'] ?? null,
                'reference_mail' => $data['reference_mail'],
                'reference_user' => $data['reference_user'],
                'reference_name' => $data['reference_name'],
                'stato'          => $data['stato'] ?? self::STATUS_LIST[0],
                'profile'        => $data['profile'] ?? null,
                'bill_type'      => $data['bill_type'] ?? 'month',
                'regime_fiscale' => $data['regime_fiscale'] ?? 'RF01',
                'lingua'         => $data['lingua'] ?? 'it',
                'valuta'         => $data['valuta'] ?? 'EUR',
                'iban'           => $this->normalizeIban($data['iban'] ?? null, $data['lingua'] ?? 'it'),
                'bic'            => $this->nullableStr(isset($data['bic']) ? strtoupper(str_replace(' ', '', (string) $data['bic'])) : null),
                'banca'          => $this->nullableStr($data['banca'] ?? null),
                'tipo_pagamento' => $data['tipo_pagamento'] ?? 'MP05',
                'forecast_purge_day' => (int)($data['forecast_purge_day'] ?? 10),
                'cassaprevidenziale' => $this->nullableStr($data['cassaprevidenziale'] ?? null),
                'aliquotacassa'  => $this->nullableFloat($data['aliquotacassa'] ?? null),
                'ivacassa'       => $this->nullableFloat($data['ivacassa'] ?? null),
                'importo'        => $this->toFloat($data['importo'] ?? 0),
                'sconto'         => $this->toFloat($data['sconto'] ?? 0),
                'spazio'         => $this->toFloat($data['spazio'] ?? 0),
                'seats'          => (int)($data['seats'] ?? 1),
                'utente_ins'     => $user['usr_id'],
                'utente_upd'     => $user['usr_id'],
            ]);

            $companyId = (int) $this->db->insertId();

            // Stati di default di task e issue (personalizzabili poi dall'Admin)
            ($this->statusService ?? new StatusService($this->db))->seed($companyId);

            // Utente Admin iniziale della nuova company — nessuna password:
            // riceverà il link per impostarla al primo accesso (come per gli utenti normali)
            $adminResetToken = bin2hex(random_bytes(32));
            $this->db->insert('user', [
                'usr_id'                 => $data['reference_user'],
                'name'                   => $data['reference_name'],
                'email'                  => $data['reference_mail'],
                'gruppo'                 => 'Admin',
                'company_id'             => $companyId,
                'valid'                  => 1,
                'notification_mail'      => 1,
                'lang'                   => $data['lingua'] ?? 'it',   // email di benvenuto nella lingua della company
                'reset_password'         => 2,
                'token_reset'            => $adminResetToken,
                'reset_link_sent'        => 0,
                'token_reset_expire'     => date('Y-m-d H:i:s', strtotime('+24 hours')),
                'read_notification_time' => date('Y-m-d H:i:s'),
            ]);

            // Prima fattura di abbonamento (periodo mensile/annuale in base a bill_type)
            if (!\Geco\Support\Standalone::enabled()) {
                $this->createSubscriptionInvoice($this->findById($companyId), $user['usr_id']);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => 'Errore nella creazione della company: ' . $e->getMessage(), 'data' => null];
        }

        // Invio best-effort dopo il commit: se fallisce, reset_link_sent resta 0
        // e può essere ripreso dal job bin/send-pending-mail.php senza rigenerare il token.
        $sent = $this->mailService->sendSignup($data['reference_mail'], $data['reference_name'], $data['reference_user'], $adminResetToken);
        if ($sent) {
            $this->db->update('user', ['reset_link_sent' => 1], 'usr_id=%s', $data['reference_user']);
        }

        return ['success' => true, 'message' => 'Company creata', 'data' => $this->findById($companyId)];
    }

    // ---------------------------------------------------------------
    // Aggiorna una company esistente
    // ---------------------------------------------------------------
    public function update(int $id, array $data, array $user): ?array
    {
        $currentLingua = (string) ($this->db->queryFirstField('SELECT lingua FROM company WHERE id = %i', $id) ?: 'it');
        $fields = array_filter([
            'name'      => $data['name']      ?? null,
            'piva'      => $data['piva']      ?? null,
            'cf'        => isset($data['cf']) ? $this->nullableStr($data['cf']) : null,
            'pec'       => $data['pec']       ?? null,
            'telefono'  => isset($data['telefono']) ? $this->nullableStr($data['telefono']) : null,
            'sede'      => $data['sede']      ?? null,
            'nazione'   => $data['nazione']   ?? null,
            'stato'     => $data['stato']     ?? null,
            'profile'   => $data['profile']   ?? null,
            'bill_type' => $data['bill_type'] ?? null,
            'regime_fiscale'     => $data['regime_fiscale']     ?? null,
            'lingua'             => $data['lingua']             ?? null,
            'valuta'             => $data['valuta']             ?? null,
            'iban'               => isset($data['iban']) ? $this->normalizeIban($data['iban'], $data['lingua'] ?? $currentLingua) : null,
            'bic'                => isset($data['bic']) ? $this->nullableStr(strtoupper(str_replace(' ', '', (string) $data['bic']))) : null,
            'banca'              => isset($data['banca']) ? $this->nullableStr($data['banca']) : null,
            'tipo_pagamento'     => $data['tipo_pagamento']     ?? null,
            'forecast_purge_day' => isset($data['forecast_purge_day']) ? (int)$data['forecast_purge_day'] : null,
            'cassaprevidenziale' => isset($data['cassaprevidenziale']) ? $this->nullableStr($data['cassaprevidenziale']) : null,
            'aliquotacassa'      => isset($data['aliquotacassa']) ? $this->nullableFloat($data['aliquotacassa']) : null,
            'ivacassa'           => isset($data['ivacassa'])      ? $this->nullableFloat($data['ivacassa'])      : null,
            'importo'   => isset($data['importo']) ? $this->toFloat($data['importo']) : null,
            'sconto'    => isset($data['sconto'])  ? $this->toFloat($data['sconto'])  : null,
            'spazio'    => isset($data['spazio'])  ? $this->toFloat($data['spazio'])  : null,
            'seats'     => isset($data['seats']) ? (int)$data['seats'] : null,
        ], fn($v) => $v !== null);

        // Dati bancari: un campo inviato vuoto viene svuotato (il filtro sopra scarta i null)
        foreach (['iban', 'bic', 'banca'] as $bankField) {
            if (array_key_exists($bankField, $data) && trim((string) $data[$bankField]) === '') {
                $fields[$bankField] = null;
            }
        }

        if (!empty($fields)) {
            $fields['utente_upd'] = $user['usr_id'];
            $this->db->update('company', $fields, 'id=%i', $id);
        }

        return $this->findById($id);
    }

    // ---------------------------------------------------------------
    // Validazione
    // ---------------------------------------------------------------
    public function validate(array $data, bool $isUpdate = false, ?int $companyId = null): array
    {
        $errors = [];

        // Stato effettivo dopo la modifica: i campi non inviati restano quelli salvati.
        $current = ($isUpdate && $companyId !== null)
            ? ($this->db->queryFirstRow('SELECT lingua, valuta, piva, pec FROM company WHERE id = %i', $companyId) ?: [])
            : [];
        $lingua = $data['lingua'] ?? $current['lingua'] ?? 'it';
        $valuta = $data['valuta'] ?? $current['valuta'] ?? 'EUR';

        if (!in_array($lingua, self::LANGUAGES, true)) {
            $errors[] = 'Lingua non valida';
        }
        if (!in_array($valuta, self::CURRENCIES, true)) {
            $errors[] = 'Valuta non valida';
        } elseif ($lingua === 'it' && $valuta !== 'EUR') {
            $errors[] = 'Le company in lingua italiana (fatturazione elettronica) fatturano solo in EUR';
        }

        if (!$isUpdate) {
            // P.IVA e PEC servono alla fatturazione elettronica SDI: obbligatorie solo per le company italiane.
            $required = ['name', 'reference_mail', 'reference_user', 'reference_name'];
            if ($lingua === 'it') {
                array_push($required, 'piva', 'pec');
            }
            foreach ($required as $field) {
                if (empty($data[$field])) {
                    $errors[] = "Il campo '$field' è obbligatorio";
                }
            }
        } elseif ($lingua === 'it' && ($current['lingua'] ?? 'it') !== 'it') {
            // Passaggio da en a it: servono i dati per lo SDI
            foreach (['piva', 'pec'] as $field) {
                if (empty($data[$field]) && empty($current[$field])) {
                    $errors[] = "Il campo '$field' è obbligatorio per le company in lingua italiana";
                }
            }
        }

        // Dati bancari: IBAN valido per le company italiane; per le estere basta un numero di conto plausibile
        if (isset($data['iban']) && trim((string) $data['iban']) !== '') {
            $iban = (string) $data['iban'];
            if ($lingua === 'it' && !self::isValidIban($iban)) {
                $errors[] = 'IBAN non valido';
            } elseif ($lingua !== 'it' && !preg_match('/^[A-Za-z0-9 \-]{4,40}$/', trim($iban))) {
                $errors[] = 'IBAN o numero di conto non valido';
            }
        }
        if (isset($data['bic']) && trim((string) $data['bic']) !== ''
            && !preg_match('/^[A-Za-z]{6}[A-Za-z0-9]{2}([A-Za-z0-9]{3})?$/', str_replace(' ', '', (string) $data['bic']))) {
            $errors[] = 'BIC/SWIFT non valido';
        }

        if (!empty($data['reference_mail']) && !filter_var($data['reference_mail'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'La mail di riferimento non è valida';
        }
        if (!empty($data['pec']) && !filter_var($data['pec'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'PEC non valida';
        }
        // Limitato a 1-28 per esistere in ogni mese (compreso febbraio non bisestile).
        if (isset($data['forecast_purge_day']) && $data['forecast_purge_day'] !== '') {
            $day = (int) $data['forecast_purge_day'];
            if ($day < 1 || $day > 28) {
                $errors[] = 'Il giorno di pulizia dei previsionali deve essere tra 1 e 28';
            }
        }

        return $errors;
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------
    // ---------------------------------------------------------------
    // Fattura di abbonamento SaaS (company_id=0, vedi CronService per il
    // job ricorrente generate-saas-invoices) — usata
    // sia alla creazione della company (primo periodo) sia dal job
    // ricorrente per i rinnovi successivi. Un solo punto per la numerazione
    // e la struttura della fattura evita che i due percorsi divergano nel tempo.
    // ---------------------------------------------------------------
    public function createSubscriptionInvoice(array $company, string $actorUsrId, ?\DateTimeInterface $periodDate = null): int
    {
        $periodDate ??= new \DateTimeImmutable();
        $billType = $company['bill_type'] ?? 'month';

        $year = date('Y');
        // Numerazione scoped su company_id=0: è una sequenza UNICA per tutta
        // la piattaforma (l'emittente è sempre il gestore SaaS, non il
        // singolo tenant), mai quella del tenant che viene fatturato.
        $last = (int) $this->db->queryFirstField(
            'SELECT MAX(CAST(SUBSTR(numero, 6, 4) AS UNSIGNED)) FROM invoice WHERE SUBSTR(numero, 1, 4) = %s AND company_id = 0',
            $year
        );
        $numero = $year . '-' . str_pad((string)($last + 1), 4, '0', STR_PAD_LEFT);

        $descrizione = $billType === 'year'
            ? 'Period ' . $periodDate->format('Y')
            : 'Period ' . $periodDate->format('Y-m');

        $saas = $this->settings['saas'] ?? [];

        $this->db->insert('invoice', [
            'lingua' => 'it',
            'valuta' => 'EUR',
            'numero'           => $numero,
            'descrizione'      => $descrizione,
            // Dati dell'emittente = il gestore della piattaforma SaaS
            // (configurabili via .env, vedi SAAS_PROVIDER_* in .env.example)
            'for_intestazione' => $saas['provider_name']     ?? '',
            'for_piva'         => $saas['provider_piva']     ?? '',
            'for_cf'           => $this->nullableStr($saas['provider_cf'] ?? null),
            'for_sede'         => $saas['provider_sede']     ?? '',
            'for_telefono'     => $saas['provider_telefono'] ?? '',
            'for_mail'         => $saas['provider_mail']     ?? '',
            'for_pec'          => $saas['provider_pec']      ?? '',
            'client_id'        => $company['id'],
            'cli_intestazione' => $company['name'],
            'cli_piva'         => $company['piva'],
            'cli_cf'           => $this->nullableStr($company['cf'] ?? null),
            'cli_sede'         => $company['sede'] ?? '',
            'cli_telefono'     => $this->nullableStr($company['telefono'] ?? null),
            'cli_pec'          => $company['pec'],
            'tipo_doc'         => \Geco\Support\InvoiceDocType::INVOICE,
            'data_emissione'   => date('Y-m-d'),
            'data_scadenza'    => date('Y-m-d'),
            'cond_pagamento'   => 'MP05',
            // Fattura già emessa/confermata: è un ciclo automatico di
            // fatturazione SaaS, non richiede revisione manuale come una
            // fattura normale in bozza.
            'status'           => 'confermata',
            // company_id=0 è il bucket riservato alle fatture SaaS verso i
            // tenant: SOLO SuperAdmin vede fatture con questo company_id
            // (vedi InvoiceService::listForUser). Va sempre hardcoded a 0.
            'company_id'       => 0,
            'utente_ins'       => $actorUsrId,
            'utente_upd'       => $actorUsrId,
        ]);

        $invoiceId = (int) $this->db->insertId();
        $sconto    = $this->toFloat($company['sconto'] ?? 0);
        $importo   = $this->toFloat($company['importo'] ?? 0);

        if ($billType === 'year') {
            $codiceDettaglio = $periodDate->format('Y') . '00';
            $imponibile      = ($importo - $sconto) * 12;
        } else {
            $codiceDettaglio = $periodDate->format('Ym');
            $imponibile      = $importo - $sconto;
        }

        // Aliquota IVA standard (22%) — allineare se necessario alle aliquote configurate
        $aliquotaIva = 22;
        $imposta     = $imponibile * $aliquotaIva / 100;

        $this->db->insert('invoice_detail', [
            'invoice_id'       => $invoiceId,
            'id_progetto'      => 0,
            'codice'           => $codiceDettaglio,
            'descrizione'      => $descrizione,
            'quantita'         => 1,
            'importo_unitario' => $importo,
            'aliquota_iva'     => $aliquotaIva,
            'imponibile'       => $imponibile,
            'imposta'          => $imposta,
            'sconto'           => $sconto,
            'utente_ins'       => $actorUsrId,
            'utente_upd'       => $actorUsrId,
        ]);

        return $invoiceId;
    }

    /**
     * Genera le fatture di abbonamento per i periodi scaduti — usato dal job
     * ricorrente `generate-saas-invoices` (vedi CronService). Fattura solo le
     * company con stato 'Attiva': una in prova non ha ancora un abbonamento
     * da rinnovare, una sospesa/cessata non va ri-fatturata automaticamente
     * (decisione ragionevole di default — se la politica di fatturazione
     * dev'essere diversa, es. fatturare anche le sospese, va cambiato qui).
     */
    public function generateDueSubscriptionInvoices(): array
    {
        $companies = $this->db->query("SELECT * FROM company WHERE stato = 'Attiva'");
        $generated = [];
        $skipped   = 0;

        foreach ($companies as $company) {
            $last = $this->db->queryFirstRow(
                'SELECT data_emissione FROM invoice WHERE company_id = 0 AND client_id = %i ORDER BY data_emissione DESC LIMIT 1',
                $company['id']
            );

            if (!$last) {
                // Nessuna fattura di abbonamento pregressa (non dovrebbe
                // succedere: la prima viene creata alla creazione della
                // company) — non genero nulla senza un punto di partenza
                // per calcolare la prossima scadenza.
                $skipped++;
                continue;
            }

            $lastDate = new \DateTimeImmutable($last['data_emissione']);
            $billType = $company['bill_type'] ?? 'month';
            $nextDue  = $billType === 'year' ? $lastDate->modify('+1 year') : $lastDate->modify('+1 month');

            if ($nextDue > new \DateTimeImmutable()) {
                continue; // non ancora scaduta
            }

            $this->createSubscriptionInvoice($company, 'system', $nextDue);
            $generated[] = $company['name'];
        }

        return ['generated' => count($generated), 'companies' => $generated, 'skipped' => $skipped];
    }

    /**
     * Company italiane: IBAN senza spazi e in maiuscolo. Company estere: l'IBAN
     * o il numero di conto così come inserito (solo spazi ai bordi tolti).
     */
    private function normalizeIban(mixed $v, string $lingua): ?string
    {
        $v = $this->nullableStr($v);
        if ($v === null) {
            return null;
        }
        return $lingua === 'it' ? strtoupper(preg_replace('/\s+/', '', $v)) : trim($v);
    }

    /** Controllo formale dell'IBAN (formato + cifre di controllo mod 97, ISO 13616). */
    public static function isValidIban(string $iban): bool
    {
        $iban = strtoupper(preg_replace('/\s+/', '', $iban));
        if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }
        $rearranged = substr($iban, 4) . substr($iban, 0, 4);
        $numeric = '';
        foreach (str_split($rearranged) as $ch) {
            $numeric .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
        }
        $rest = 0;
        foreach (str_split($numeric, 7) as $chunk) {
            $rest = (int) ($rest . $chunk) % 97;
        }
        return $rest === 1;
    }

    private function nullableStr(mixed $v): ?string
    {
        if ($v === null || $v === '' || $v === 'undefined') {
            return null;
        }
        return (string) $v;
    }

    private function toFloat(mixed $v): float
    {
        return (float) str_replace(',', '.', (string) $v);
    }

    private function nullableFloat(mixed $v): ?float
    {
        if ($v === null || $v === '' || $v === 'undefined') {
            return null;
        }
        return $this->toFloat($v);
    }
}