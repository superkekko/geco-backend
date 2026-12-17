<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;

class DashboardService
{
    // Tipologie fatture positive e negative (speculare alla config originale)
    private const INVOICE_POSITIVE = \Geco\Support\InvoiceDocType::POSITIVE;
    private const INVOICE_ACTIVE_STATUS = ['Inviata', 'Pagata'];

    public function __construct(
        private readonly MeekroDB      $db,
        private readonly AccessService $accessService,
    ) {}

    // ---------------------------------------------------------------
    // Dashboard disponibili per l'utente in base al gruppo
    // ---------------------------------------------------------------
    public function availableFor(array $user): array
    {
        $groups = array_map('trim', explode(',', $user['group'] ?? ''));
        $all    = [];

        $map = [
            'operation'  => ['User', 'Tech Leader'],
            'project'    => ['Project Manager', 'Project Supervisor'],
            'prjSummary' => ['Project Supervisor'],
            'sell'       => ['Seller'],
            'sellSummary'=> ['Seller Supervisor'],
            'hr'         => ['Human Resource'],
            'accounting' => ['Accounting'],
            'admin'      => ['Admin'],
            'superadmin' => ['SuperAdmin'],
        ];

        foreach ($map as $dash => $roles) {
            if (!empty(array_intersect($groups, $roles))) {
                $all[] = $dash;
            }
        }

        return $all;
    }

    // ---------------------------------------------------------------
    // Dashboard di default salvata dall'utente (letta fresca dal DB:
    // il JWT non la contiene tra i suoi claim, quindi qui evitiamo di
    // affidarci a un valore potenzialmente non aggiornato/mai presente)
    // ---------------------------------------------------------------
    public function defaultFor(array $user): ?string
    {
        $value = $this->db->queryFirstField(
            'SELECT dashboard_default FROM user WHERE usr_id = %s',
            $user['usr_id']
        );

        return $value !== null && $value !== '' ? $value : null;
    }

    // ---------------------------------------------------------------
    // Dashboard operativa — task e issue assegnati all'utente
    // ---------------------------------------------------------------
    public function operation(array $user): array
    {
        $taskIds  = $this->accessService->getAccessibleIds($user['usr_id'], $user['group'], $user['company_id'], 'task');
        $issueIds = $this->accessService->getAccessibleIds($user['usr_id'], $user['group'], $user['company_id'], 'issue');

        $taskStatusEnd  = $this->getConfigValue('task_status_end',  'Completato');
        $issueStatusEnd = $this->getConfigValue('issue_status_end', 'Chiusa');

        // Contatori task
        $taskStats = $this->buildItemStats($taskIds, 'task', 'data_fine', $taskStatusEnd);

        // Prossime scadenze task (max 10)
        $upcomingTasks = empty($taskIds) ? [] : $this->db->query(
            "SELECT t.id, t.codice, t.nome, t.stato, t.data_fine, t.avanzamento,
                    p.codice AS prj_codice, p.nome AS prj_nome
             FROM task t
             JOIN project p ON p.id = t.id_progetto
             WHERE t.id IN %li
               AND t.data_fine IS NOT NULL
               AND t.data_completamento IS NULL
               AND t.stato <> %s
             ORDER BY t.data_fine ASC LIMIT 10",
            $taskIds, $taskStatusEnd
        );

        // Contatori issue
        $issueStats = $this->buildItemStats($issueIds, 'issue', 'data_scadenza', $issueStatusEnd);

        // Prossime scadenze issue (max 10)
        $upcomingIssues = empty($issueIds) ? [] : $this->db->query(
            "SELECT i.id, i.codice, i.nome, i.stato, i.data_scadenza,
                    p.codice AS prj_codice, p.nome AS prj_nome
             FROM issue i
             JOIN project p ON p.id = i.id_progetto
             WHERE i.id IN %li
               AND i.data_scadenza IS NOT NULL
               AND i.data_completamento IS NULL
               AND i.stato <> %s
             ORDER BY i.data_scadenza ASC LIMIT 10",
            $issueIds, $issueStatusEnd
        );

        // Trend ultimi 30 giorni (task e issue completati per giorno)
        $trend = $this->buildCompletionTrend($taskIds, $issueIds, $taskStatusEnd, $issueStatusEnd);

        return [
            'task'  => array_merge($taskStats,  ['upcoming' => $upcomingTasks]),
            'issue' => array_merge($issueStats, ['upcoming' => $upcomingIssues]),
            'trend' => $trend,
        ];
    }

    // ---------------------------------------------------------------
    // Dashboard progetto — KPI su task/issue per i progetti assegnati
    // ---------------------------------------------------------------
    public function project(array $user, bool $isSupervisor = false): array
    {
        $projectIds = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'prj'
        );

        $taskStatusEnd  = $this->getConfigValue('task_status_end',  'Completato');
        $issueStatusEnd = $this->getConfigValue('issue_status_end', 'Chiusa');
        $prjStatusEnd   = $this->getConfigValue('prj_status_end',   'Chiuso');

        $openProjectIds = empty($projectIds) ? [0] : ($this->db->queryFirstColumn(
            'SELECT id FROM project WHERE id IN %li AND stato <> %s ORDER BY id',
            $projectIds, $prjStatusEnd
        ) ?: [0]);

        // KPI task
        $taskKpi = $this->buildProjectTaskKpi($openProjectIds, $taskStatusEnd);

        // KPI issue
        $issueKpi = $this->buildProjectIssueKpi($openProjectIds, $issueStatusEnd);

        // Task per progetto (grafico stacked bar)
        $taskStatuses = $this->getStatusList('task');
        $taskChart    = $this->buildTaskIssueByProjectChart($openProjectIds, 'task', $taskStatuses);

        // Issue per progetto
        $issueStatuses = $this->getStatusList('issue');
        $issueChart    = $this->buildTaskIssueByProjectChart($openProjectIds, 'issue', $issueStatuses);

        // Marginalità progetti (solo se abilitata)
        $margins = $this->buildMarginData($openProjectIds);

        return [
            'task'     => $taskKpi,
            'issue'    => $issueKpi,
            'taskChart'=> $taskChart,
            'issueChart'=> $issueChart,
            'margins'  => $margins,
            'is_supervisor' => $isSupervisor,
        ];
    }

    // ---------------------------------------------------------------
    // Dashboard vendite — pipeline, fatturato, tasso aggiudicazione
    // ---------------------------------------------------------------
    public function sell(array $user, bool $isSupervisor = false): array
    {
        $clientIds = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'client'
        );

        if (empty($clientIds)) {
            return $this->emptyDashboard('sell');
        }

        $clientStatusEnd       = $this->getConfigValue('client_status_end',    'Cessato');
        $quotationStatusWon    = $this->getConfigValue('quotation_status_won',  'Vinta');
        $quotationStatusLoss   = $this->getConfigValue('quotation_status_loss', 'Persa');

        $openClientIds = $this->db->queryFirstColumn(
            'SELECT id FROM client WHERE id IN %li AND status <> %s ORDER BY id',
            $clientIds, $clientStatusEnd
        ) ?: [0];

        $cy = (int) date('Y');
        $py = $cy - 1;

        // Offerte aggiudicate CY vs PY
        $offerCY = (float)($this->db->queryFirstField(
            'SELECT ROUND(SUM(importo),2) FROM quotation WHERE client_id IN %li AND YEAR(data_chiusura)=%i AND stato=%s',
            $clientIds, $cy, $quotationStatusWon
        ) ?? 0);
        $offerPY = (float)($this->db->queryFirstField(
            'SELECT ROUND(SUM(importo),2) FROM quotation WHERE client_id IN %li AND YEAR(data_chiusura)=%i AND stato=%s',
            $clientIds, $py, $quotationStatusWon
        ) ?? 0);

        // Fatturato CY vs PY
        $invoiceCY = $this->calcInvoiceTotal($clientIds, $cy, useClientId: true);
        $invoicePY = $this->calcInvoiceTotal($clientIds, $py, useClientId: true);

        // Pipeline pesata
        $pipeline = (float)($this->db->queryFirstField(
            'SELECT ROUND(SUM(importo*affidabilita/100),2) FROM quotation WHERE client_id IN %li AND YEAR(data_chiusura)=%i AND stato NOT IN %ls',
            $clientIds, $cy, [$quotationStatusWon, $quotationStatusLoss]
        ) ?? 0);

        // Tasso aggiudicazione CY
        $wonCY  = (int)($this->db->queryFirstField('SELECT COUNT(id) FROM quotation WHERE client_id IN %li AND YEAR(data_chiusura)=%i AND stato=%s', $clientIds, $cy, $quotationStatusWon) ?? 0);
        $lostCY = (int)($this->db->queryFirstField('SELECT COUNT(id) FROM quotation WHERE client_id IN %li AND YEAR(data_chiusura)=%i AND stato=%s', $clientIds, $cy, $quotationStatusLoss) ?? 0);
        $wonRate = ($wonCY + $lostCY > 0) ? round($wonCY / ($wonCY + $lostCY) * 100, 1) : 0;

        // Grafico offerte mensili CY vs PY
        $monthlyQuotations = $this->buildMonthlyQuotations($clientIds, $cy, $py, $quotationStatusWon);

        // Offerte per stato
        $quotationsByStatus = $this->buildQuotationsByStatus($clientIds, $cy);

        return [
            'kpi' => [
                'offer_cy'  => $offerCY,
                'offer_py'  => $offerPY,
                'offer_yoy' => $this->yoyRate($offerCY, $offerPY),
                'invoice_cy'=> $invoiceCY,
                'invoice_py'=> $invoicePY,
                'invoice_yoy'=> $this->yoyRate($invoiceCY, $invoicePY),
                'pipeline'  => $pipeline,
                'won_rate'  => $wonRate,
                'active_clients' => count($openClientIds),
            ],
            'charts' => [
                'monthly_quotations'  => $monthlyQuotations,
                'quotations_by_status'=> $quotationsByStatus,
            ],
            'is_supervisor' => $isSupervisor,
        ];
    }

    // ---------------------------------------------------------------
    // Dashboard HR — risorse umane
    // ---------------------------------------------------------------
    public function hr(array $user): array
    {
        $employeeIds = $this->db->queryFirstColumn(
            'SELECT id FROM employee WHERE company_id = %i', $user['company_id']
        ) ?: [0];

        $activeStatus    = $this->getConfigValue('employee_status_active',    'Attivo');
        $nonActiveStatus = $this->getConfigValue('employee_status_nonactive', 'Cessato');
        $cy = (int) date('Y');
        $py = $cy - 1;

        $activeCount = (int)($this->db->queryFirstField('SELECT COUNT(1) FROM employee WHERE id IN %li AND status=%s', $employeeIds, $activeStatus) ?? 0);
        $startCY     = (int)($this->db->queryFirstField('SELECT COUNT(1) FROM employee WHERE id IN %li AND status=%s AND YEAR(data_inizio)=%i', $employeeIds, $activeStatus, $cy) ?? 0);
        $startPY     = (int)($this->db->queryFirstField('SELECT COUNT(1) FROM employee WHERE id IN %li AND status=%s AND YEAR(data_inizio)=%i', $employeeIds, $activeStatus, $py) ?? 0);
        $endCY       = (int)($this->db->queryFirstField('SELECT COUNT(1) FROM employee WHERE id IN %li AND status=%s AND YEAR(data_fine)=%i',  $employeeIds, $nonActiveStatus, $cy) ?? 0);
        $endPY       = (int)($this->db->queryFirstField('SELECT COUNT(1) FROM employee WHERE id IN %li AND status=%s AND YEAR(data_fine)=%i',  $employeeIds, $nonActiveStatus, $py) ?? 0);
        $avgRal      = (float)($this->db->queryFirstField('SELECT AVG(ral) FROM employee WHERE id IN %li AND status=%s', $employeeIds, $activeStatus) ?? 0);

        // Andamento risorse ultimi 10 anni
        $lastYears     = array_map(fn($i) => (string)($cy - $i), range(10, 0));
        $employeeByYear = array_map(fn($y) => (int)($this->db->queryFirstField(
            'SELECT COUNT(1) FROM employee WHERE id IN %li AND status=%s AND YEAR(data_inizio)<=%s AND (YEAR(data_fine)>=%s OR data_fine IS NULL)',
            $employeeIds, $activeStatus, $y, $y
        ) ?? 0), $lastYears);

        return [
            'kpi' => [
                'active'          => $activeCount,
                'started_cy'      => $startCY,
                'started_py'      => $startPY,
                'start_yoy'       => $this->yoyRate($startCY, $startPY),
                'ended_cy'        => $endCY,
                'ended_py'        => $endPY,
                'end_yoy'         => $this->yoyRate($endCY, $endPY),
                'avg_ral'         => round($avgRal, 0),
                'in_selection'    => (int)($this->db->queryFirstField("SELECT COUNT(1) FROM employee WHERE id IN %li AND status='Selezione'", $employeeIds) ?? 0),
            ],
            'charts' => [
                'trend_years'     => ['labels' => $lastYears, 'data' => $employeeByYear],
            ],
        ];
    }

    // ---------------------------------------------------------------
    // Dashboard contabilità — fatturato, pagato, scaduto, rapportini
    // ---------------------------------------------------------------
    public function accounting(array $user): array
    {
        $invoiceIds  = $this->accessService->getAccessibleIds($user['usr_id'], $user['group'], $user['company_id'], 'invoice');
        $timesheetIds = $this->accessService->getAccessibleIds($user['usr_id'], $user['group'], $user['company_id'], 'timesheet');

        $cy = (int) date('Y');
        $py = $cy - 1;

        $invoiceCY     = $this->calcInvoiceTotal($invoiceIds, $cy);
        $invoicePY     = $this->calcInvoiceTotal($invoiceIds, $py);
        $invoicePaidCY = $this->calcInvoiceTotal($invoiceIds, $cy, statusFilter: ['Pagata']);
        $invoicePaidPY = $this->calcInvoiceTotal($invoiceIds, $py, statusFilter: ['Pagata']);

        $invoiceOverdue = (float)($this->db->queryFirstField(
            "SELECT SUM(d.imponibile)-SUM(d.sconto)
             FROM invoice_detail d JOIN invoice i ON i.id=d.invoice_id
             WHERE i.id IN %li AND i.data_scadenza < NOW() AND i.status='Inviata' AND i.tipo_doc IN %ls",
            $invoiceIds, self::INVOICE_POSITIVE
        ) ?? 0);

        // Fatture scadute per cliente
        $overdueByClient = $this->buildOverdueByClient($invoiceIds);

        // Rapportini
        $currentMonth = date('Y-m');
        $lastMonth    = date('Y-m', strtotime('-1 month'));

        $timeshCurrent  = empty($timesheetIds) ? 0 : (int)($this->db->queryFirstField("SELECT COUNT(id) FROM timesheet WHERE id IN %li AND period=%s", $timesheetIds, $currentMonth) ?? 0);
        $timeshPast     = empty($timesheetIds) ? 0 : (int)($this->db->queryFirstField("SELECT COUNT(id) FROM timesheet WHERE id IN %li AND period=%s", $timesheetIds, $lastMonth) ?? 0);
        $timeshToApprove = empty($timesheetIds) ? 0 : (int)($this->db->queryFirstField("SELECT COUNT(id) FROM timesheet WHERE id IN %li AND status='inviato'", $timesheetIds) ?? 0);

        // Spese approvate CY vs PY
        $expensesCY = empty($timesheetIds) ? 0 : (float)($this->db->queryFirstField("SELECT SUM(spese) FROM timesheet t JOIN timesheet_detail d ON t.id=d.id_timesheet WHERE t.id IN %li AND t.status='approvato' AND LEFT(t.period, 4)=%s", $timesheetIds, (string) $cy) ?? 0);
        $expensesPY = empty($timesheetIds) ? 0 : (float)($this->db->queryFirstField("SELECT SUM(spese) FROM timesheet t JOIN timesheet_detail d ON t.id=d.id_timesheet WHERE t.id IN %li AND t.status='approvato' AND LEFT(t.period, 4)=%s", $timesheetIds, (string) $py) ?? 0);

        return [
            'kpi' => [
                'invoice_cy'      => round($invoiceCY, 2),
                'invoice_py'      => round($invoicePY, 2),
                'invoice_yoy'     => $this->yoyRate($invoiceCY, $invoicePY),
                'invoice_paid_cy' => round($invoicePaidCY, 2),
                'invoice_paid_py' => round($invoicePaidPY, 2),
                'invoice_paid_yoy'=> $this->yoyRate($invoicePaidCY, $invoicePaidPY),
                'invoice_overdue' => round($invoiceOverdue, 2),
                'timesh_current'  => $timeshCurrent,
                'timesh_past'     => $timeshPast,
                'timesh_to_approve'=> $timeshToApprove,
                'expenses_cy'     => round($expensesCY, 2),
                'expenses_py'     => round($expensesPY, 2),
            ],
            'charts' => [
                'overdue_by_client' => $overdueByClient,
            ],
        ];
    }

    // ---------------------------------------------------------------
    // Dashboard admin — utenti, spazio, pagamenti
    // ---------------------------------------------------------------
    public function admin(array $user): array
    {
        $companyData = $this->db->queryFirstRow(
            'SELECT * FROM company WHERE id = %i', $user['company_id']
        );

        $userIds = $this->db->queryFirstColumn(
            'SELECT id FROM user WHERE company_id = %i', $user['company_id']
        ) ?: [0];

        $activeUsers = (int)($this->db->queryFirstField(
            "SELECT COUNT(id) FROM user WHERE id IN %li AND valid=1 AND gruppo NOT LIKE '%Admin%'", $userIds
        ) ?? 0);

        // Spazio occupato
        $usrIds       = $this->db->queryFirstColumn('SELECT usr_id FROM user WHERE id IN %li', $userIds) ?: [''];
        $occupiedMb   = (float)($this->db->queryFirstField("SELECT SUM(dimension) FROM files WHERE deleted<>1 AND upload_result=1 AND utente_ins IN %ls", $usrIds) ?? 0) / 1024 / 1024;
        $totalMb      = ((float)($companyData['spazio'] ?? 1));
        $freePercent  = $totalMb > 0 ? round(($totalMb - $occupiedMb) / $totalMb * 100, 1) : 0;

        // Distribuzione utenti per ruolo
        $roles       = $this->getUserRoleDistribution($user['company_id']);

        // Pagamenti GECO (fatture interne company_id=0, client_id=company)
        $payments    = $this->db->query(
            'SELECT i.id AS invoice_id, d.*, d.imponibile+d.imposta AS totale, i.data_scadenza, i.status
             FROM invoice_detail d JOIN invoice i ON i.id=d.invoice_id
             WHERE i.company_id=%i AND i.client_id=%i',
            0, $user['company_id']
        );

        return [
            'kpi' => [
                'active_users' => $activeUsers,
                'total_seats'  => (int)($companyData['seats'] ?? 0),
                'storage_free_pct' => $freePercent,
                'storage_used_mb'  => round($occupiedMb, 2),
                'storage_total_mb' => round($totalMb, 2),
            ],
            'roles'    => $roles,
            'payments' => $payments,
        ];
    }

    // ---------------------------------------------------------------
    // Dashboard SuperAdmin — panoramica su tutte le company (multi-tenant)
    // ---------------------------------------------------------------
    // Panoramica sui tenant stessi (stato abbonamenti, posti occupati, spazio)
    // più statistiche aggregate di login lette da `login_log`.
    public function superadmin(array $user): array
    {
        $companies = $this->db->query(
            "SELECT c.id, c.name, c.stato, c.seats, c.spazio, c.importo, c.sconto,
                    (SELECT COUNT(u.id) FROM user u WHERE u.company_id = c.id AND u.gruppo <> 'Admin' AND u.valid = 1) AS occupied_seats,
                    (SELECT COALESCE(SUM(f.dimension),0) FROM files f
                     JOIN user u2 ON u2.usr_id = f.utente_ins
                     WHERE u2.company_id = c.id AND f.deleted <> 1 AND f.upload_result = 1) AS occupied_storage
             FROM company c
             ORDER BY c.name ASC"
        );

        $byStatus = [];
        foreach ($companies as $c) {
            $byStatus[$c['stato']] = ($byStatus[$c['stato']] ?? 0) + 1;
        }

        $totalSeats     = array_sum(array_column($companies, 'seats'));
        $occupiedSeats  = array_sum(array_column($companies, 'occupied_seats'));
        $totalStorageMb = array_sum(array_column($companies, 'spazio'));
        $usedStorageMb  = array_sum(array_column($companies, 'occupied_storage')) / 1024 / 1024;
        $activeStatus   = $this->getConfigValue('company_status_active', 'Attiva');
        $activeRevenue  = array_sum(array_map(
            fn($c) => $c['stato'] === $activeStatus ? ((float)$c['importo'] - (float)$c['sconto']) : 0,
            $companies
        ));

        // Statistiche aggregate login (browser/paese) — ultimi 90 giorni.
        // `country` è valorizzato solo se dietro un reverse proxy che inietta
        // un header di geolocalizzazione (Cloudflare o simili), altrimenti
        // resta vuoto.
        $browserRows = $this->db->query(
            "SELECT browser, COUNT(1) AS n FROM login_log
             WHERE tms_ins >= DATE_SUB(NOW(), INTERVAL 90 DAY)
             GROUP BY browser ORDER BY n DESC"
        );
        $countryRows = $this->db->query(
            "SELECT country, COUNT(1) AS n FROM login_log
             WHERE tms_ins >= DATE_SUB(NOW(), INTERVAL 90 DAY) AND country IS NOT NULL AND country <> ''
             GROUP BY country ORDER BY n DESC"
        );

        return [
            'kpi' => [
                'total_companies'    => count($companies),
                'active_companies'   => $byStatus[$activeStatus] ?? 0,
                'total_seats'        => $totalSeats,
                'occupied_seats'     => $occupiedSeats,
                'storage_used_mb'    => round($usedStorageMb, 2),
                'storage_total_mb'   => round($totalStorageMb, 2),
                'active_revenue'     => round($activeRevenue, 2),
            ],
            'charts' => [
                'companies_by_status' => [
                    'labels' => array_keys($byStatus),
                    'data'   => array_values($byStatus),
                ],
                'browsers' => [
                    'labels' => array_map([\Geco\Support\I18n::class, 'translate'], array_column($browserRows, 'browser')),
                    'data'   => array_map('intval', array_column($browserRows, 'n')),
                ],
                'countries' => [
                    'labels' => array_column($countryRows, 'country'),
                    'data'   => array_map('intval', array_column($countryRows, 'n')),
                ],
            ],
            'companies' => $companies,
        ];
    }

    // ---------------------------------------------------------------
    // Helpers privati
    // ---------------------------------------------------------------

    private function buildItemStats(array $ids, string $table, string $dateField, string $statusEnd): array
    {
        if (empty($ids)) {
            return ['completed' => 0, 'open' => 0, 'overdue' => 0];
        }

        $completed = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM $table WHERE id IN %li AND stato=%s", $ids, $statusEnd) ?? 0);
        $open      = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM $table WHERE id IN %li AND stato<>%s", $ids, $statusEnd) ?? 0);
        $overdue   = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM $table WHERE id IN %li AND stato<>%s AND $dateField <= NOW()", $ids, $statusEnd) ?? 0);

        return compact('completed', 'open', 'overdue');
    }

    private function buildCompletionTrend(array $taskIds, array $issueIds, string $taskEnd, string $issueEnd): array
    {
        $labels = [];
        $tasks  = [];
        $issues = [];

        for ($i = 30; $i >= 0; $i--) {
            $date     = date('Y-m-d', strtotime("-$i days"));
            $labels[] = date('m-d', strtotime("-$i days"));
            $tasks[]  = empty($taskIds)  ? 0 : (int)($this->db->queryFirstField("SELECT COUNT(id) FROM task  WHERE id IN %li AND stato=%s AND data_completamento=%s", $taskIds,  $taskEnd,  $date) ?? 0);
            $issues[] = empty($issueIds) ? 0 : (int)($this->db->queryFirstField("SELECT COUNT(id) FROM issue WHERE id IN %li AND stato=%s AND data_completamento=%s", $issueIds, $issueEnd, $date) ?? 0);
        }

        return compact('labels', 'tasks', 'issues');
    }

    private function buildProjectTaskKpi(array $projectIds, string $statusEnd): array
    {
        $overdue  = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM task WHERE id_progetto IN %li AND stato<>%s AND data_fine<=NOW()", $projectIds, $statusEnd) ?? 0);
        $open     = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM task WHERE id_progetto IN %li AND stato<>%s", $projectIds, $statusEnd) ?? 0);
        $closed   = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM task WHERE id_progetto IN %li AND stato=%s", $projectIds, $statusEnd) ?? 0);
        $ontime   = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM task WHERE id_progetto IN %li AND stato=%s AND data_fine>=data_completamento", $projectIds, $statusEnd) ?? 0);
        $rate     = $closed > 0 ? round($ontime / $closed * 100, 1) : 0;

        return compact('overdue', 'open', 'closed', 'rate');
    }

    private function buildProjectIssueKpi(array $projectIds, string $statusEnd): array
    {
        $overdue = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM issue WHERE id_progetto IN %li AND stato<>%s AND data_scadenza<=NOW()", $projectIds, $statusEnd) ?? 0);
        $open    = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM issue WHERE id_progetto IN %li AND stato<>%s", $projectIds, $statusEnd) ?? 0);
        $closed  = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM issue WHERE id_progetto IN %li AND stato=%s", $projectIds, $statusEnd) ?? 0);
        $ontime  = (int)($this->db->queryFirstField("SELECT COUNT(id) FROM issue WHERE id_progetto IN %li AND stato=%s AND data_scadenza>=data_completamento", $projectIds, $statusEnd) ?? 0);
        $rate    = $closed > 0 ? round($ontime / $closed * 100, 1) : 0;

        return compact('overdue', 'open', 'closed', 'rate');
    }

    private function buildTaskIssueByProjectChart(array $projectIds, string $table, array $statuses): array
    {
        $projects = $this->db->query(
            "SELECT p.id, CONCAT(p.codice,' - ',p.nome) AS label
             FROM project p WHERE p.id IN %li
               AND EXISTS (SELECT 1 FROM $table t WHERE t.id_progetto=p.id)
             ORDER BY p.id",
            $projectIds
        );

        $labels = array_column($projects, 'label');
        $pids   = array_column($projects, 'id');
        $data   = [];

        foreach ($statuses as $status) {
            $counts = [];
            foreach ($pids as $pid) {
                $counts[] = (int)($this->db->queryFirstField(
                    "SELECT COUNT(id) FROM $table WHERE id_progetto=%i AND stato=%s", $pid, $status
                ) ?? 0);
            }
            $data[$status] = $counts;
        }

        $ids = $pids;
        return compact('labels', 'data', 'statuses', 'ids');
    }

    private function buildMarginData(array $projectIds): array
    {
        $projects = $this->db->query(
            'SELECT id, CONCAT(codice,\' - \',nome) AS label,
                    ROUND((bc_ricavo-bc_costo)/NULLIF(bc_ricavo,0)*100,2) AS margin_bc,
                    ROUND(margine_ytd,2) AS margin_ytd,
                    ROUND(margine_ytg,2) AS margin_ytg
             FROM project WHERE id IN %li ORDER BY id',
            $projectIds
        );

        return [
            'labels'      => array_column($projects, 'label'),
            'ids'         => array_column($projects, 'id'),
            'margin_bc'   => array_column($projects, 'margin_bc'),
            'margin_ytd'  => array_column($projects, 'margin_ytd'),
            'margin_ytg'  => array_column($projects, 'margin_ytg'),
        ];
    }

    private function buildMonthlyQuotations(array $clientIds, int $cy, int $py, string $wonStatus): array
    {
        $months = ['01','02','03','04','05','06','07','08','09','10','11','12'];
        $dataCY = [];
        $dataPY = [];

        foreach ($months as $m) {
            $dataCY[] = (float)($this->db->queryFirstField(
                "SELECT COALESCE(ROUND(SUM(importo),2),0) FROM quotation WHERE client_id IN %li AND DATE_FORMAT(data_chiusura,'%Y')=%s AND DATE_FORMAT(data_chiusura,'%m')<=%s AND stato=%s",
                $clientIds, (string)$cy, $m, $wonStatus
            ) ?? 0);
            $dataPY[] = (float)($this->db->queryFirstField(
                "SELECT COALESCE(ROUND(SUM(importo),2),0) FROM quotation WHERE client_id IN %li AND DATE_FORMAT(data_chiusura,'%Y')=%s AND DATE_FORMAT(data_chiusura,'%m')<=%s AND stato=%s",
                $clientIds, (string)$py, $m, $wonStatus
            ) ?? 0);
        }

        return ['labels' => $months, 'cy' => $dataCY, 'py' => $dataPY];
    }

    private function buildQuotationsByStatus(array $clientIds, int $cy): array
    {
        $statuses = $this->db->queryFirstColumn(
            'SELECT DISTINCT stato FROM quotation WHERE client_id IN %li AND YEAR(data_chiusura)=%i ORDER BY stato',
            $clientIds, $cy
        ) ?: [];

        $values  = [];
        $numbers = [];

        foreach ($statuses as $s) {
            $values[]  = (float)($this->db->queryFirstField('SELECT ROUND(SUM(importo),2) FROM quotation WHERE client_id IN %li AND YEAR(data_chiusura)=%i AND stato=%s', $clientIds, $cy, $s) ?? 0);
            $numbers[] = (int)($this->db->queryFirstField('SELECT COUNT(id) FROM quotation WHERE client_id IN %li AND YEAR(data_chiusura)=%i AND stato=%s', $clientIds, $cy, $s) ?? 0);
        }

        return compact('statuses', 'values', 'numbers');
    }

    private function buildOverdueByClient(array $invoiceIds): array
    {
        if (empty($invoiceIds)) {
            return ['labels' => [], 'values' => []];
        }

        $rows = $this->db->query(
            "SELECT i.cli_intestazione AS label,
                    SUM(d.imponibile)-SUM(d.sconto) AS value
             FROM invoice_detail d JOIN invoice i ON i.id=d.invoice_id
             WHERE i.id IN %li AND i.data_scadenza < NOW() AND i.status='Inviata' AND i.tipo_doc IN %ls
             GROUP BY i.cli_intestazione ORDER BY value DESC",
            $invoiceIds, self::INVOICE_POSITIVE
        );

        return [
            'labels' => array_column($rows, 'label'),
            'values' => array_map(fn($r) => round((float)$r['value'], 2), $rows),
        ];
    }

    private function getUserRoleDistribution(int $companyId): array
    {
        $roles = $this->db->query(
            "SELECT gruppo, COUNT(id) AS count
             FROM user
             WHERE company_id=%i AND valid=1
             GROUP BY gruppo
             ORDER BY count DESC",
            $companyId
        );

        return [
            'labels' => array_column($roles, 'gruppo'),
            'data'   => array_map(fn($r) => (int)$r['count'], $roles),
        ];
    }

    private function calcInvoiceTotal(array $ids, int $year, bool $useClientId = false, array $statusFilter = self::INVOICE_ACTIVE_STATUS): float
    {
        if (empty($ids)) {
            return 0.0;
        }

        $filterField = $useClientId ? 'i.client_id' : 'i.id';

        $pos = (float)($this->db->queryFirstField(
            "SELECT SUM(d.imponibile)-SUM(d.sconto) FROM invoice_detail d JOIN invoice i ON i.id=d.invoice_id
             WHERE $filterField IN %li AND YEAR(i.data_emissione)=%i AND i.status IN %ls AND i.tipo_doc IN %ls",
            $ids, $year, $statusFilter, self::INVOICE_POSITIVE
        ) ?? 0);

        $neg = (float)($this->db->queryFirstField(
            "SELECT SUM(d.imponibile) FROM invoice_detail d JOIN invoice i ON i.id=d.invoice_id
             WHERE $filterField IN %li AND YEAR(i.data_emissione)=%i AND i.status IN %ls AND i.tipo_doc NOT IN %ls",
            $ids, $year, $statusFilter, self::INVOICE_POSITIVE
        ) ?? 0);

        return $pos - $neg;
    }

    private function getStatusList(string $type): array
    {
        return match ($type) {
            'task'  => ['Da fare', 'In corso', 'In verifica', 'Completato'],
            'issue' => ['Aperta', 'In corso', 'In verifica', 'Chiusa'],
            default => [],
        };
    }

    private function getConfigValue(string $key, string $default): string
    {
        $val = $this->db->queryFirstField(
            "SELECT value FROM system_variables WHERE name=%s", $key
        );
        return $val ?? $default;
    }

    private function yoyRate(float $cy, float $py): ?float
    {
        if ($py == 0) {
            return null;
        }
        return round(($cy - $py) / abs($py) * 100, 1);
    }

    private function emptyDashboard(string $type): array
    {
        return ['kpi' => [], 'charts' => [], 'message' => 'Nessun dato disponibile'];
    }
}