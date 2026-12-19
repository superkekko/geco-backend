<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\I18n;
use DateInterval;
use DatePeriod;
use DateTime;
use Geco\Support\Pagination;
use MeekroDB;

class TimesheetService
{
    public function __construct(
        private readonly MeekroDB      $db,
        private readonly AccessService $accessService,
        private readonly HolidayService $holidayService,
    ) {}

    // ---------------------------------------------------------------
    // Contatori ferie/permessi: propri per tutti, elenco completo per chi
    // ha visibilità piena sulle persone (Admin/HR/Accounting — vedi
    // UserService::getAccessibleUserIds() per lo stesso criterio usato
    // altrove nell'app).
    // ---------------------------------------------------------------
    public function getLeaveCounters(array $user): array
    {
        $groups  = array_map('trim', explode(',', $user['group'] ?? ''));
        $seesAll = (bool) array_intersect(['Admin', 'Human Resource', 'Accounting'], $groups);

        $people = $seesAll
            ? $this->db->query(
                'SELECT usr_id, name, ferie_annuali, permessi_annuali FROM user
                 WHERE company_id = %i AND valid = 1 ORDER BY name',
                $user['company_id']
            )
            : $this->db->query(
                'SELECT usr_id, name, ferie_annuali, permessi_annuali FROM user WHERE usr_id = %s',
                $user['usr_id']
            );

        if (empty($people)) {
            return ['own' => null, 'all' => null];
        }

        $usrIds = array_column($people, 'usr_id');

        // Solo i timesheet approvati contribuiscono al "consumato" — stessa
        // logica delle altre chiusure definitive dell'app (fatture
        // 'confermata', preventivi 'Vinta'/'Persa': non si contano bozze o
        // stati ancora in corso). Si raggruppa per header di timesheet (t.id)
        // perché l'ore_lav di riferimento per convertire ore->giorni ferie
        // può cambiare da un periodo all'altro per lo stesso utente.
        $rows = $this->db->query(
            "SELECT t.id, t.user_id, t.ore_lav, d.attivita, SUM(d.ore) AS ore
             FROM timesheet_detail d
             JOIN timesheet t ON t.id = d.id_timesheet
             WHERE t.user_id IN %ls AND t.status = 'approvato' AND d.attivita IN %ls
             GROUP BY t.id, t.user_id, t.ore_lav, d.attivita",
            $usrIds, ['Ferie', 'Permesso']
        );

        $ferieByUser = $permessiByUser = [];
        foreach ($rows as $r) {
            if ($r['attivita'] === 'Ferie') {
                $oreLav = (float) $r['ore_lav'] ?: 8.0;
                $ferieByUser[$r['user_id']] = ($ferieByUser[$r['user_id']] ?? 0) + ((float) $r['ore'] / $oreLav);
            } else {
                $permessiByUser[$r['user_id']] = ($permessiByUser[$r['user_id']] ?? 0) + (float) $r['ore'];
            }
        }

        $counters = [];
        foreach ($people as $p) {
            $ferieTotali       = (float) ($p['ferie_annuali'] ?? 0);
            $permessiTotali    = (float) ($p['permessi_annuali'] ?? 0);
            $ferieConsumate    = round($ferieByUser[$p['usr_id']] ?? 0, 2);
            $permessiConsumate = round($permessiByUser[$p['usr_id']] ?? 0, 2);

            $counters[$p['usr_id']] = [
                'usr_id'   => $p['usr_id'],
                'name'     => $p['name'],
                'ferie'    => [
                    'totali'      => $ferieTotali,
                    'consumate'   => $ferieConsumate,
                    'disponibili' => round($ferieTotali - $ferieConsumate, 2),
                ],
                'permessi' => [
                    'totali'      => $permessiTotali,
                    'consumate'   => $permessiConsumate,
                    'disponibili' => round($permessiTotali - $permessiConsumate, 2),
                ],
            ];
        }

        return [
            'own' => $counters[$user['usr_id']] ?? null,
            'all' => $seesAll ? array_values($counters) : null,
        ];
    }

    // ---------------------------------------------------------------
    // Lista timesheet accessibili all'utente
    // ---------------------------------------------------------------
    public function listForUser(array $user, array $filters = []): array
    {
        $ids = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'timesheet'
        );

        if (empty($ids)) {
            return Pagination::empty($filters);
        }

        $where  = 'WHERE t.id IN %li';
        $params = [$ids];

        if (!empty($filters['status'])) {
            $where   .= ' AND t.status = %s';
            $params[] = $filters['status'];
        } elseif (!empty($filters['exclude_closed'])) {
            // Nasconde di default i timesheet gia' approvati (non richiedono
            // piu' attenzione); ignorato se e' stato scelto uno stato specifico.
            $where   .= ' AND t.status NOT IN %ls';
            $params[] = ['approvato'];
        }

        if (!empty($filters['q'])) {
            $where   .= ' AND (u.name LIKE %ss OR t.period LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM timesheet t JOIN user u ON u.usr_id = t.user_id $where",
            ...$params
        );

        $rows = $this->db->query(
            "SELECT t.*, u.name AS user_name
             FROM timesheet t
             JOIN user u ON u.usr_id = t.user_id
             $where
             ORDER BY t.period DESC, t.user_id ASC
             $limitSql",
            ...[...$params, ...$limitParams]
        );

        $this->addSummaryColumns($rows);

        return ['data' => $rows, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    // Arricchisce le righe della lista con i totali richiesti da
    // TimesheetListView (ferie, permessi, spese, straordinari): calcolati
    // solo per la pagina corrente, non per l'intero elenco.
    private function addSummaryColumns(array &$rows): void
    {
        if (empty($rows)) {
            return;
        }

        $tsIds = array_column($rows, 'id');
        $oreLavById = array_column($rows, 'ore_lav', 'id');

        $ferieByTs = $permessoByTs = $expensesByTs = $overtimeByTs = [];

        // Ferie / permessi: ore totali per tipo di attività non legata a
        // progetto (vedi NON_PROJECT_ACTIVITIES lato FE)
        foreach ($this->db->query(
            "SELECT id_timesheet, attivita, SUM(ore) AS ore
             FROM timesheet_detail
             WHERE id_timesheet IN %li AND attivita IN %ls
             GROUP BY id_timesheet, attivita",
            $tsIds, ['Ferie', 'Permesso']
        ) as $r) {
            if ($r['attivita'] === 'Ferie') {
                $ferieByTs[$r['id_timesheet']] = (float) $r['ore'];
            } else {
                $permessoByTs[$r['id_timesheet']] = (float) $r['ore'];
            }
        }

        // Spese totali: timesheet_detail.spese è già il totale cache delle
        // righe di timesheet_expenses per quel giorno (vedi recalcExpenses())
        foreach ($this->db->query(
            "SELECT id_timesheet, SUM(spese) AS spese
             FROM timesheet_detail WHERE id_timesheet IN %li GROUP BY id_timesheet",
            $tsIds
        ) as $r) {
            $expensesByTs[$r['id_timesheet']] = (float) $r['spese'];
        }

        // Straordinari = ore lavorate nei giorni festivi/weekend (holiday=1,
        // contano per intero) + ore oltre il default contrattuale nei giorni
        // lavorativi. Il confronto col default va fatto sul totale ore del
        // GIORNO (non riga per riga: uno stesso giorno può avere più righe
        // su progetti diversi), quindi prima si aggrega per (timesheet, data).
        foreach ($this->db->query(
            "SELECT id_timesheet, SUM(ore) AS ore
             FROM timesheet_detail WHERE id_timesheet IN %li AND holiday = 1
             GROUP BY id_timesheet",
            $tsIds
        ) as $r) {
            $overtimeByTs[$r['id_timesheet']] = (float) $r['ore'];
        }
        foreach ($this->db->query(
            "SELECT id_timesheet, data, SUM(ore) AS ore
             FROM timesheet_detail WHERE id_timesheet IN %li AND holiday = 0
             GROUP BY id_timesheet, data",
            $tsIds
        ) as $r) {
            $extra = (float) $r['ore'] - (float) ($oreLavById[$r['id_timesheet']] ?? 0);
            if ($extra > 0) {
                $overtimeByTs[$r['id_timesheet']] = ($overtimeByTs[$r['id_timesheet']] ?? 0) + $extra;
            }
        }

        foreach ($rows as &$row) {
            $row['ore_ferie']         = $ferieByTs[$row['id']] ?? 0;
            $row['ore_permesso']      = $permessoByTs[$row['id']] ?? 0;
            $row['spese_totali']      = $expensesByTs[$row['id']] ?? 0;
            $row['ore_straordinario'] = $overtimeByTs[$row['id']] ?? 0;
        }
        unset($row);
    }

    // ---------------------------------------------------------------
    // Dettaglio singolo timesheet
    // ---------------------------------------------------------------
    public function findById(int $id): ?array
    {
        $timesh = $this->db->queryFirstRow(
            "SELECT t.*, u.name AS user_name
             FROM timesheet t
             JOIN user u ON u.usr_id = t.user_id
             WHERE t.id = %i",
            $id
        );

        if (!$timesh) {
            return null;
        }

        $timesh['detail'] = $this->db->query(
            "SELECT d.*, CONCAT(p.codice,' - ',p.nome) AS progetto
             FROM timesheet_detail d
             LEFT JOIN project p ON p.id = d.id_project
             WHERE d.id_timesheet = %i
             ORDER BY d.data ASC",
            $id
        );

        $timesh['expenses'] = $this->db->query(
            "SELECT e.*, d.data, d.attivita,
                    CONCAT(p.codice,' - ',p.nome) AS progetto
             FROM timesheet_expenses e
             JOIN timesheet_detail d ON d.id = e.timesh_detail_id
             LEFT JOIN project p ON p.id = d.id_project
             WHERE d.id_timesheet = %i",
            $id
        );

        $timesh['files'] = $this->db->query(
            "SELECT * FROM files
             WHERE reference = 'timesheet' AND id_reference = %i AND deleted = 0",
            $id
        );

        $timesh['start_of_month'] = date('Y-m-01', strtotime($timesh['period']));
        $timesh['end_of_month']   = date('Y-m-t',  strtotime($timesh['period']));

        return $timesh;
    }

    // ---------------------------------------------------------------
    // Verifica se l'utente può accedere a questo timesheet
    // ---------------------------------------------------------------
    public function userCanAccess(array $user, int $timesheetId): bool
    {
        $ids = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'timesheet'
        );
        $integerIds = array_map('intval', $ids);
        return in_array($timesheetId, $integerIds, true);
    }

    /** La riga (timesheet_detail) appartiene al timesheet indicato? */
    public function entryBelongsTo(int $timesheetId, int $entryId): bool
    {
        return $entryId > 0 && (int) $this->db->queryFirstField(
            'SELECT COUNT(1) FROM timesheet_detail WHERE id = %i AND id_timesheet = %i',
            $entryId, $timesheetId
        ) > 0;
    }

    /** La spesa appartiene a una riga del timesheet indicato? */
    public function expenseBelongsTo(int $timesheetId, int $expenseId): bool
    {
        return $expenseId > 0 && (int) $this->db->queryFirstField(
            'SELECT COUNT(1) FROM timesheet_expenses e
             JOIN timesheet_detail d ON d.id = e.timesh_detail_id
             WHERE e.id = %i AND d.id_timesheet = %i',
            $expenseId, $timesheetId
        ) > 0;
    }

    // ---------------------------------------------------------------
    // Genera il timesheet per un utente/mese
    // Crea header + righe giornaliere (una per ogni giorno del mese)
    // ---------------------------------------------------------------
    public function generate(array $data, array $user): array
    {
        $userId = $data['user_id'] ?? $user['usr_id'];
        $period = date('Y-m', strtotime($data['period'] ?? date('Y-m')));

        // Controlla se esiste già
        $exists = $this->db->queryFirstField(
            "SELECT id FROM timesheet WHERE user_id = %s AND period = %s",
            $userId, $period
        );

        if ($exists) {
            return ['success' => false, 'message' => "Timesheet per $period già esistente", 'data' => null];
        }

        // Recupera costo e ore lavorative dell'utente
        $userData = $this->db->queryFirstRow(
            'SELECT costo, ore_lav, sede, site_id FROM user WHERE usr_id = %s',
            $userId
        );

        if (empty($userData) || empty($userData['ore_lav'])) {
            return ['success' => false, 'message' => 'Utente non configurato (costo/ore mancanti)', 'data' => null];
        }

        // Crea header timesheet
        $this->db->insert('timesheet', [
            'user_id'    => $userId,
            'cost'       => $userData['costo'],
            'ore_lav'    => $userData['ore_lav'],
            'period'     => $period,
            'status'     => 'aperto',
            'company_id' => $user['company_id'],
            'utente_ins' => $user['usr_id'],
            'utente_upd' => $user['usr_id'],
        ]);

        $timesheetId = $this->db->insertId();

        // Crea righe giornaliere
        $startMonth = new DateTime(date('Y-m-01', strtotime($period)));
        $endMonth   = new DateTime(date('Y-m-t',  strtotime($period)));
        $endMonth->modify('+1 day');
        $dateRange  = new DatePeriod($startMonth, new DateInterval('P1D'), $endMonth);

        foreach ($dateRange as $date) {
            $this->db->insert('timesheet_detail', [
                'id_timesheet' => $timesheetId,
                'user_id'      => $userId,
                'data'         => $date->format('Y-m-d'),
                'holiday'      => $this->holidayService->isHoliday($date, $userData['sede'] ?? 'IT', $userData['site_id'] !== null ? (int) $userData['site_id'] : null),
                'utente_ins'   => $user['usr_id'],
                'utente_upd'   => $user['usr_id'],
            ]);
        }

        return ['success' => true, 'message' => 'Timesheet generato', 'data' => $this->findById((int)$timesheetId)];
    }

    // ---------------------------------------------------------------
    // Aggiunge o aggiorna una riga di dettaglio
    // ---------------------------------------------------------------
    public function addEntry(int $timesheetId, array $data, array $user): array
    {
        $u = $this->db->queryFirstRow('SELECT sede, site_id FROM user WHERE usr_id = %s', $user['usr_id']) ?: [];
        $sede   = $u['sede'] ?? 'IT';
        $siteId = isset($u['site_id']) ? (int) $u['site_id'] : null;

        $this->db->insert('timesheet_detail', [
            'id_timesheet' => $timesheetId,
            'user_id'      => $user['usr_id'],
            'data'         => $data['data'],
            // Senza questo la colonna userebbe il DEFAULT 0 anche per una
            // data di weekend/festivo, rompendo l'evidenziazione e i totali
            // per chi aggiunge manualmente una voce in quei giorni.
            'holiday'      => $this->holidayService->isHoliday(new DateTime($data['data']), $sede ?: 'IT', $siteId),
            'attivita'     => $data['attivita']  ?? null,
            'dettagli'     => $data['dettagli']  ?? null,
            'id_project'   => $this->nullableInt($data['id_project'] ?? null),
            'ore'          => $this->nullableFloat($data['ore'] ?? null),
            'utente_ins'   => $user['usr_id'],
            'utente_upd'   => $user['usr_id'],
        ]);

        // Rimuove la riga vuota placeholder per lo stesso giorno (se esiste)
        $emptyRow = $this->db->queryFirstField(
            "SELECT id FROM timesheet_detail
             WHERE id_timesheet = %i AND data = %s AND attivita IS NULL AND id != %i",
            $timesheetId, $data['data'], $this->db->insertId()
        );
        if ($emptyRow) {
            $this->db->delete('timesheet_detail', 'id=%i', $emptyRow);
        }

        return ['success' => true, 'message' => 'Riga aggiunta', 'data' => $this->findById((int)$timesheetId)];
    }

    public function editEntry(int $entryId, array $data, array $user): array
    {
        $entry = $this->db->queryFirstRow('SELECT * FROM timesheet_detail WHERE id = %i', $entryId);
        if (!$entry) {
            return ['success' => false, 'message' => 'Riga non trovata', 'data' => null];
        }

        // array_key_exists, non ??: quest'ultimo tratta un valore esplicito
        // null come "non fornito" e ripiegherebbe sul vecchio valore, il che
        // impedirebbe di azzerare 'attivita' (torno a "Progetto") o
        // 'id_project' (passo a una voce non di progetto) via editEntry.
        $attivita  = array_key_exists('attivita', $data)   ? $data['attivita']   : $entry['attivita'];
        $idProject = array_key_exists('id_project', $data) ? $data['id_project'] : $entry['id_project'];

        $this->db->update('timesheet_detail', [
            'attivita'   => $attivita,
            'dettagli'   => $data['dettagli']  ?? $entry['dettagli'],
            'id_project' => $this->nullableInt($idProject),
            'ore'        => $this->nullableFloat($data['ore'] ?? $entry['ore']),
            'utente_upd' => $user['usr_id'],
        ], 'id=%i', $entryId);

        return ['success' => true, 'message' => 'Riga aggiornata', 'data' => $this->findById((int)$entry['id_timesheet'])];
    }

    public function deleteEntry(int $entryId): array
    {
        $entry = $this->db->queryFirstRow('SELECT * FROM timesheet_detail WHERE id = %i', $entryId);
        if (!$entry) {
            return ['success' => false, 'message' => 'Riga non trovata', 'data' => null];
        }

        // Cancella anche le spese collegate
        $this->db->delete('timesheet_expenses', 'timesh_detail_id=%i', $entryId);
        $this->db->delete('timesheet_detail', 'id=%i', $entryId);

        return ['success' => true, 'message' => 'Riga eliminata', 'data' => $this->findById((int)$entry['id_timesheet'])];
    }

    // ---------------------------------------------------------------
    // Cambio di stato con logica di validazione e contabilizzazione
    // ---------------------------------------------------------------
    public function changeStatus(int $timesheetId, string $newStatus, array $user): array
    {
        $timesh    = $this->db->queryFirstRow('SELECT * FROM timesheet WHERE id = %i', $timesheetId);
        $preStatus = $timesh['status'] ?? '';

        return match ($newStatus) {
            'inviato'  => $this->submitTimesheet($timesheetId, $timesh, $user),
            'approvato'=> $this->approveTimesheet($timesheetId, $timesh, $user),
            'aperto'   => $this->reopenTimesheet($timesheetId, $timesh, $preStatus, $user),
            default    => ['success' => false, 'message' => I18n::t("Stato '{s}' non valido", ['s' => I18n::t($newStatus)]), 'errors' => []],
        };
    }

    // ---------------------------------------------------------------
    // Gestione spese
    // ---------------------------------------------------------------
    public function addExpense(int $detailId, array $data, array $user): array
    {
        $this->db->insert('timesheet_expenses', [
            'timesh_detail_id' => $detailId,
            'expense_type'     => $data['expense_type'],
            'value'            => $this->toFloat($data['value'] ?? 0),
            'note'             => $data['note'] ?? null,
            'utente_ins'       => $user['usr_id'],
            'utente_upd'       => $user['usr_id'],
        ]);

        $this->recalcExpenses($detailId, $user);

        $timesheetId = $this->db->queryFirstField(
            'SELECT id_timesheet FROM timesheet_detail WHERE id = %i', $detailId
        );

        return ['success' => true, 'message' => 'Spesa aggiunta', 'data' => $this->findById((int)$timesheetId)];
    }

    public function editExpense(int $expenseId, array $data, array $user): array
    {
        $expense = $this->db->queryFirstRow(
            'SELECT * FROM timesheet_expenses WHERE id = %i', $expenseId
        );
        if (!$expense) {
            return ['success' => false, 'message' => 'Spesa non trovata', 'data' => null];
        }

        $this->db->update('timesheet_expenses', [
            'timesh_detail_id' => $data['timesh_detail_id'] ?? $expense['timesh_detail_id'],
            'expense_type'     => $data['expense_type']     ?? $expense['expense_type'],
            'value'            => $this->toFloat($data['value'] ?? $expense['value']),
            'note'             => $data['note']             ?? $expense['note'],
            'utente_upd'       => $user['usr_id'],
        ], 'id=%i', $expenseId);

        $this->recalcExpenses($expense['timesh_detail_id'], $user);

        $timesheetId = $this->db->queryFirstField(
            'SELECT id_timesheet FROM timesheet_detail WHERE id = %i', $expense['timesh_detail_id']
        );

        return ['success' => true, 'message' => 'Spesa aggiornata', 'data' => $this->findById((int)$timesheetId)];
    }

    public function deleteExpense(int $expenseId, array $user): array
    {
        $expense = $this->db->queryFirstRow(
            'SELECT * FROM timesheet_expenses WHERE id = %i', $expenseId
        );
        if (!$expense) {
            return ['success' => false, 'message' => 'Spesa non trovata', 'data' => null];
        }

        $detailId = $expense['timesh_detail_id'];
        $this->db->delete('timesheet_expenses', 'id=%i', $expenseId);
        $this->recalcExpenses($detailId, $user);

        $timesheetId = $this->db->queryFirstField(
            'SELECT id_timesheet FROM timesheet_detail WHERE id = %i', $detailId
        );

        return ['success' => true, 'message' => 'Spesa eliminata', 'data' => $this->findById((int)$timesheetId)];
    }

    // ---------------------------------------------------------------
    // Validazione
    // ---------------------------------------------------------------
    public function validate(array $data): array
    {
        $errors = [];

        if (empty($data['period'])) {
            $errors[] = 'Il periodo (YYYY-MM) è obbligatorio';
        } elseif (!preg_match('/^\d{4}-\d{2}$/', $data['period'])) {
            $errors[] = 'Il formato del periodo deve essere YYYY-MM';
        }

        return $errors;
    }

    // ---------------------------------------------------------------
    // Privati — logica di stato
    // ---------------------------------------------------------------

    private function submitTimesheet(int $id, array $timesh, array $user): array
    {
        $errors = $this->validateForSubmission($id, $timesh);

        if (!empty($errors)) {
            $this->db->update('timesheet', ['error_message' => implode('; ', $errors)], 'id=%i', $id);
            return ['success' => false, 'message' => 'Validazione fallita', 'errors' => $errors, 'data' => null];
        }

        $this->db->update('timesheet', [
            'status'        => 'inviato',
            'error_message' => null,
        ], 'id=%i', $id);

        return ['success' => true, 'message' => 'Timesheet inviato', 'data' => $this->findById($id)];
    }

    private function approveTimesheet(int $id, array $timesh, array $user): array
    {
        $this->db->update('timesheet', [
            'status'        => 'approvato',
            'error_message' => null,
        ], 'id=%i', $id);

        // Contabilizza i costi sui progetti
        $details = $this->db->query(
            'SELECT * FROM timesheet_detail WHERE id_timesheet = %i', $id
        );

        foreach ($details as $row) {
            if (empty($row['id_project']) || empty($row['ore'])) {
                continue;
            }

            $importo = -(($row['ore'] / $timesh['ore_lav']) * $timesh['cost'] + abs((float)($row['spese'] ?? 0)));

            $this->db->insert('project_avanzamento', [
                'id_progetto' => $row['id_project'],
                'codice'      => $row['user_id'],
                'voce'        => $timesh['period'],
                'dettagli'    => $row['dettagli'],
                'tipologia'   => 'costi',
                'rapportino'  => 1,
                'data'        => $row['data'],
                'importo'     => round($importo, 4),
                'utente_ins'  => $user['usr_id'],
                'utente_upd'  => $user['usr_id'],
            ]);

            $this->db->update('timesheet_detail', [
                'prj_avanz_id' => $this->db->insertId(),
            ], 'id=%i', $row['id']);
        }

        return ['success' => true, 'message' => 'Timesheet approvato e costi contabilizzati', 'data' => $this->findById($id)];
    }

    private function reopenTimesheet(int $id, array $timesh, string $preStatus, array $user): array
    {
        $this->db->update('timesheet', ['status' => 'aperto'], 'id=%i', $id);

        // Se era approvato, rimuove i costi già contabilizzati
        if ($preStatus === 'approvato') {
            $avanzIds = $this->db->queryFirstColumn(
                'SELECT prj_avanz_id FROM timesheet_detail WHERE id_timesheet = %i AND prj_avanz_id IS NOT NULL',
                $id
            );
            if (!empty($avanzIds)) {
                $this->db->query('DELETE FROM project_avanzamento WHERE id IN %li', $avanzIds);
                $this->db->query('UPDATE timesheet_detail SET prj_avanz_id = NULL WHERE id_timesheet = %i', $id);
            }
        }

        return ['success' => true, 'message' => 'Timesheet riaperto', 'data' => $this->findById($id)];
    }

    private function validateForSubmission(int $id, array $timesh): array
    {
        $errors = [];

        $u = $this->db->queryFirstRow('SELECT sede, site_id FROM user WHERE usr_id = %s', $timesh['user_id']) ?: [];
        $sede   = $u['sede'] ?? 'IT';
        $siteId = isset($u['site_id']) ? (int) $u['site_id'] : null;

        // Tutti i giorni *lavorativi* del mese (esclusi weekend e festività)
        // devono avere almeno le ore minime richieste. L'elenco dei giorni
        // lavorativi attesi è calcolato dal calendario reale
        // (HolidayService), non dalle righe presenti in tabella: una riga
        // placeholder di un weekend/festivo può essere stata cancellata
        // dall'utente senza che questo sia un errore di compilazione.
        $workingDays = $this->workingDaysOf($timesh['period'], $sede ?: 'IT', $siteId);

        $hoursByDay = [];
        foreach ($this->db->query(
            'SELECT data, IFNULL(SUM(ore), 0) AS ore
             FROM timesheet_detail
             WHERE id_timesheet = %i AND holiday = 0
             GROUP BY data',
            $id
        ) as $row) {
            $hoursByDay[$row['data']] = (float) $row['ore'];
        }

        $missingDays = array_values(array_filter(
            $workingDays,
            fn ($date) => ($hoursByDay[$date] ?? 0) < (float) $timesh['ore_lav']
        ));

        if (!empty($missingDays)) {
            $shown = array_slice($missingDays, 0, 5);
            $suffix = count($missingDays) > 5 ? sprintf(' e altri %d giorni', count($missingDays) - 5) : '';
            $errors[] = sprintf(
                'Ore mancanti o insufficienti (minimo %sh) per: %s%s',
                $timesh['ore_lav'], implode(', ', $shown), $suffix
            );
        }

        // Se ci sono spese deve esserci un allegato
        $detailIds = $this->db->queryFirstColumn(
            'SELECT id FROM timesheet_detail WHERE id_timesheet = %i', $id
        );
        if (!empty($detailIds)) {
            $expenseCount = (int) $this->db->queryFirstField(
                'SELECT COUNT(1) FROM timesheet_expenses WHERE timesh_detail_id IN %li', $detailIds
            );
            $attachmentCount = (int) $this->db->queryFirstField(
                "SELECT COUNT(1) FROM files WHERE reference = 'timesheet' AND id_reference = %i AND deleted != 1",
                $id
            );
            if ($expenseCount > 0 && $attachmentCount === 0) {
                $errors[] = 'Sono presenti spese ma manca il documento giustificativo allegato';
            }
        }

        return $errors;
    }

    // Elenco (Y-m-d) dei giorni lavorativi (esclusi weekend e festività) nel
    // mese di $period, per il paese $sede — stesso calcolo usato in
    // generate() per decidere quali righe marcare come holiday=1.
    private function workingDaysOf(string $period, string $sede, ?int $siteId = null): array
    {
        $start = new DateTime(date('Y-m-01', strtotime($period)));
        $end   = new DateTime(date('Y-m-t', strtotime($period)));
        $end->modify('+1 day');
        $range = new DatePeriod($start, new DateInterval('P1D'), $end);

        $days = [];
        foreach ($range as $date) {
            if (!$this->holidayService->isHoliday($date, $sede, $siteId)) {
                $days[] = $date->format('Y-m-d');
            }
        }

        return $days;
    }

    private function recalcExpenses($detailId, array $user): void
    {
        $total = $this->db->queryFirstField(
            'SELECT SUM(value) FROM timesheet_expenses WHERE timesh_detail_id = %i', (int) $detailId
        );

        $this->db->update('timesheet_detail', [
            'spese'      => $total ?: null,
            'utente_upd' => $user['usr_id'],
        ], 'id=%i', (int) $detailId);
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