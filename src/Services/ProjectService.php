<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\Pagination;
use MeekroDB;

class ProjectService
{
    public function __construct(
        private readonly MeekroDB               $db,
        private readonly AccessService          $accessService,
        private readonly ProjectForecastService $projectForecastService,
    ) {}

    public function listForUser(string $userId, string $group, int $companyId, array $filters = []): array
    {
        $ids = $this->accessService->getAccessibleIds($userId, $group, $companyId, 'prj');

        if (empty($ids)) {
            return Pagination::empty($filters);
        }

        $where  = 'WHERE p.id IN %li';
        $params = [$ids];

        if (!empty($filters['stato'])) {
            $where   .= ' AND p.stato = %s';
            $params[] = $filters['stato'];
        } elseif (!empty($filters['exclude_closed'])) {
            // Nasconde di default i progetti chiusi per alleggerire l'elenco;
            // ignorato se e' stato scelto uno stato specifico (sopra).
            $where   .= ' AND p.stato NOT IN %ls';
            $params[] = ['Chiuso'];
        }
        if (!empty($filters['q'])) {
            $where   .= ' AND (p.codice LIKE %ss OR p.nome LIKE %ss OR c.intestazione LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM project p LEFT JOIN client c ON c.id = p.client_id $where",
            ...$params
        );

        $rows = $this->db->query(
            "SELECT
                p.id, p.client_id, p.codice, p.nome, p.tipologia, p.stato,
                p.data_apertura, p.data_chiusura, p.avanzamento, p.colore,
                c.intestazione AS cliente
             FROM project p
             LEFT JOIN client c ON c.id = p.client_id
             $where
             ORDER BY p.data_apertura DESC
             $limitSql",
            ...[...$params, ...$limitParams]
        );

        return ['data' => $rows, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    public function findById(int $id, int $companyId): ?array
    {
        return $this->db->queryFirstRow(
            'SELECT p.*,
                    um.name AS manager_nome,
                    upmo.name AS pmo_nome,
                    uv.name AS venditore_nome,
                    ut.name AS tecnico_nome,
                    us.name AS supervisor_nome
             FROM project p
             LEFT JOIN user um   ON um.usr_id = p.manager
             LEFT JOIN user upmo ON upmo.usr_id = p.pmo
             LEFT JOIN user uv   ON uv.usr_id = p.venditore
             LEFT JOIN user ut   ON ut.usr_id = p.tecnico
             LEFT JOIN user us   ON us.usr_id = p.supervisor
             WHERE p.id = %i AND p.company_id = %i',
            $id, $companyId
        ) ?: null;
    }

    public function create(array $data, array $user): array
    {
        $randomColor = $this->randomColor();

        $this->db->insert('project', [
            'codice'       => strtoupper(trim($data['codice'])),
            'nome'         => trim($data['nome']),
            'client_id'    => $data['client_id'],
            'tipologia'    => $this->nullableStr($data['tipologia'] ?? null),
            'colore'       => $randomColor,
            'stato'        => $this->nullableStr($data['stato'] ?? null) ?? 'Aperto',
            'dettagli'     => $this->nullableStr($data['dettagli'] ?? null),
            'data_apertura'=> $this->nullableStr($data['data_apertura'] ?? null),
            'data_chiusura'=> $this->nullableStr($data['data_chiusura'] ?? null),
            'manager'      => $this->nullableStr($data['manager'] ?? null),
            'supervisor'   => $this->nullableStr($data['supervisor'] ?? null),
            'pmo'          => $this->nullableStr($data['pmo'] ?? null),
            'tecnico'      => $this->nullableStr($data['tecnico'] ?? null),
            'venditore'    => $this->nullableStr($data['venditore'] ?? null),
            'avanzamento'  => (int)($data['avanzamento'] ?? 0),
            'bc_ricavo'    => $this->nullableFloat($data['bc_ricavo'] ?? null),
            'bc_costo'     => $this->nullableFloat($data['bc_costo'] ?? null),
            'company_id'   => $user['company_id'],
            'utente_ins'   => $user['usr_id'],
            'utente_upd'   => $user['usr_id'],
        ]);

        $newId = $this->db->insertId();
        return $this->findById((int)$newId, $user['company_id']);
    }

    public function update(int $id, array $data, array $user): ?array
    {
        $fields = array_filter([
            'nome'         => $data['nome'] ?? null,
            'client_id'    => $this->nullableInt($data['client_id'] ?? null),
            'tipologia'    => $this->nullableStr($data['tipologia'] ?? null),
            'stato'        => $this->nullableStr($data['stato'] ?? null),
            'dettagli'     => $this->nullableStr($data['dettagli'] ?? null),
            'data_apertura'=> $this->nullableStr($data['data_apertura'] ?? null),
            'data_chiusura'=> $this->nullableStr($data['data_chiusura'] ?? null),
            'manager'      => $this->nullableStr($data['manager'] ?? null),
            'supervisor'   => $this->nullableStr($data['supervisor'] ?? null),
            'pmo'          => $this->nullableStr($data['pmo'] ?? null),
            'tecnico'      => $this->nullableStr($data['tecnico'] ?? null),
            'venditore'    => $this->nullableStr($data['venditore'] ?? null),
            'avanzamento'  => isset($data['avanzamento']) ? (int)$data['avanzamento'] : null,
            'bc_ricavo'    => $this->nullableFloat($data['bc_ricavo'] ?? null),
            'bc_costo'     => $this->nullableFloat($data['bc_costo'] ?? null),
            'utente_upd'   => $user['usr_id'],
        ], fn($v) => $v !== null);

        if (!empty($fields)) {
            $this->db->update('project', $fields, 'id=%i AND company_id=%i', $id, $user['company_id']);
        }

        return $this->findById($id, $user['company_id']);
    }

    public function delete(int $id, int $companyId): void
    {
        $this->db->query('DELETE FROM project WHERE id=%i AND company_id=%i', $id, $companyId);
    }

    public function getEconomics(int $projectId, int $companyId): array
    {
        $project = $this->findById($projectId, $companyId);

        // I costi vengono contabilizzati da TimesheetService con importo negativo
        // (vedi approveTimesheet()): normalizziamo qui il segno per l'esposizione.
        // rapportino=1 esclude i costi previsionali (tipologia='costi' MA
        // rapportino=0, vedi ProjectForecastService): qui vogliamo solo il
        // consuntivo, il previsionale è calcolato a parte più sotto.
        $cost = $this->db->queryFirstField(
            "SELECT SUM(importo)
            FROM project_avanzamento
            WHERE id_progetto=%i
            AND tipologia=%s
            AND rapportino=1",
            $projectId,
            'costi'
        );
        $cost = abs((float)$cost);

        // I ricavi vengono contabilizzati da InvoiceService::bookRevenueOnProjects()
        // con tipologia 'fatture'. tipologia 'ricavi' (diversa apposta) è invece
        // il ricavo previsionale di ProjectForecastService, escluso qui di suo
        // dal filtro esatto sulla stringa.
        $revenue = $this->db->queryFirstField(
            "SELECT SUM(importo)
            FROM project_avanzamento
            WHERE id_progetto=%i
            AND tipologia=%s",
            $projectId,
            'fatture'
        );

        $invoiced = $this->db->queryFirstField(
            "SELECT COALESCE(SUM(d.imponibile), 0)
             FROM invoice i
             join invoice_detail d on i.id=d.invoice_id
             WHERE d.id_progetto = %i AND i.status not in ('bozza', 'annullata')",
            $projectId
        );

        // Andamento mensile cumulato di ricavi/costi, per il grafico di trend:
        // solo consuntivo, escludendo esplicitamente le righe previsionali
        // (vedi ProjectForecastService::FORECAST_WHERE) — altrimenti un costo
        // futuro inserito oggi comparirebbe nel trend storico del mese in cui
        // è previsto, prima ancora di essere reale.
        $monthlyRows = $this->db->query(
            "SELECT DATE_FORMAT(data, '%%Y-%%m') AS mese, tipologia, SUM(importo) AS totale
             FROM project_avanzamento
             WHERE id_progetto = %i
             AND NOT (tipologia = 'ricavi' OR (tipologia = 'costi' AND rapportino = 0))
             GROUP BY mese, tipologia
             ORDER BY mese ASC",
            $projectId
        );

        $months = [];
        foreach ($monthlyRows as $row) {
            $months[$row['mese']] ??= ['ricavi' => 0.0, 'costi' => 0.0];
            if ($row['tipologia'] === 'fatture') {
                $months[$row['mese']]['ricavi'] = (float)$row['totale'];
            } elseif ($row['tipologia'] === 'costi') {
                $months[$row['mese']]['costi'] = abs((float)$row['totale']);
            }
        }
        ksort($months);

        $andamento = [];
        $cumRicavi = 0.0;
        $cumCosti  = 0.0;
        foreach ($months as $mese => $vals) {
            $cumRicavi += $vals['ricavi'];
            $cumCosti  += $vals['costi'];
            $andamento[] = [
                'mese'     => $mese,
                'ricavi'   => round($cumRicavi, 2),
                'costi'    => round($cumCosti, 2),
                'margine'  => round($cumRicavi - $cumCosti, 2),
                'forecast' => false,
            ];
        }

        // Previsionale: costi/ricavi futuri inseriti a mano in project_avanzamento
        // (vedi ProjectForecastService), non ancora "certi" a sistema come
        // fatture/timesheet. Prosegue qui il trend cumulato oltre l'ultimo
        // mese reale, un punto per mese previsionale, così il grafico mostra
        // in un colpo solo dove siamo (consuntivo) e dove si va a parare
        // (proiezione) — il FE distingue i punti con forecast=true (linea
        // tratteggiata) da quelli reali.
        foreach ($this->projectForecastService->monthlyForProject($projectId) as $mese => $vals) {
            $cumRicavi += $vals['ricavi'];
            $cumCosti  += $vals['costi'];
            $andamento[] = [
                'mese'     => $mese,
                'ricavi'   => round($cumRicavi, 2),
                'costi'    => round($cumCosti, 2),
                'margine'  => round($cumRicavi - $cumCosti, 2),
                'forecast' => true,
            ];
        }

        // Totali previsionali (per le card riepilogo, non per il grafico —
        // qui sopra andamento è già comprensivo della proiezione punto per
        // punto).
        $forecast = $this->projectForecastService->totalsForProject($projectId);
        $forecastEoy = $this->projectForecastService->totalsForProject($projectId, date('Y') . '-12-31');
        $consolidated = (float) $revenue - $cost;

        return [
            'project'              => $project,
            'bc_ricavo'            => (float)($project['bc_ricavo'] ?? 0),
            'bc_costo'             => (float)($project['bc_costo'] ?? 0),
            'costo'                => $cost,
            'ricavo'               => (float)$revenue,
            'fatturato'            => (float)$invoiced,
            'margine'              => $consolidated,
            // Riquadri dell'economics:
            //  - budget: bc_ricavo - bc_costo
            //  - consolidato: rapportini (costi) e fatture (ricavi) già registrati
            //  - EoY: consolidato + previsionale con data entro il 31/12 dell'anno corrente
            //  - EoP: consolidato + tutto il previsionale (fine progetto)
            'margine_budget'       => round((float)($project['bc_ricavo'] ?? 0) - (float)($project['bc_costo'] ?? 0), 2),
            'margine_consolidato'  => round($consolidated, 2),
            'margine_eoy'          => round($consolidated + ($forecastEoy['ricavo'] - $forecastEoy['costo']), 2),
            'margine_eop'          => round($consolidated + ($forecast['ricavo'] - $forecast['costo']), 2),
            'forecast_costo'       => $forecast['costo'],
            'forecast_ricavo'      => $forecast['ricavo'],
            'margine_previsionale' => ((float)$revenue - $cost) + ($forecast['ricavo'] - $forecast['costo']),
            'andamento'            => $andamento,
        ];
    }

    public function validate(array $data, bool $isUpdate = false): array
    {
        $errors = [];

        if (!$isUpdate) {
            if (empty($data['codice'])) {
                $errors[] = 'Il codice è obbligatorio';
            } elseif (!preg_match('/^[A-Za-z0-9\-_]+$/', $data['codice'])) {
                $errors[] = 'Il codice può contenere solo lettere, numeri, trattini e underscore';
            }
        }

        if (!$isUpdate && empty($data['nome'])) {
            $errors[] = 'Il nome è obbligatorio';
        }

        if (!$isUpdate && empty($data['client_id'])) {
            $errors[] = 'Il cliente è obbligatorio';
        }

        if (!$isUpdate && empty($data['manager'])) {
            $errors[] = 'Il project manager è obbligatorio';
        }

        if (!$isUpdate && empty($data['venditore'])) {
            $errors[] = 'Il venditore è obbligatorio';
        }

        if (!empty($data['data_apertura']) && !empty($data['data_chiusura'])) {
            if ($data['data_apertura'] > $data['data_chiusura']) {
                $errors[] = 'La data di apertura non può essere successiva alla data di chiusura';
            }
        }

        if (isset($data['avanzamento'])) {
            $avanzamento = (int) $data['avanzamento'];
            if ($avanzamento < 0 || $avanzamento > 100) {
                $errors[] = 'L\'avanzamento deve essere tra 0 e 100';
            }
        }

        return $errors;
    }

    // ---------------------------------------------------------------
    // Helpers privati
    // ---------------------------------------------------------------

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 'null') {
            return null;
        }
        return (int) $value;
    }

    private function nullableFloat(mixed $value): ?float
    {
        if ($value === null || $value === '' || $value === 'null') {
            return null;
        }
        // Normalizza sia virgola che punto come separatore decimale
        return (float) str_replace(',', '.', (string) $value);
    }

    private function nullableStr(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === 'null' || $value === 'undefined') {
            return null;
        }
        return (string) $value;
    }

    private function randomColor(): string
    {
        $colors = [
            '#e74c3c','#e67e22','#f1c40f','#2ecc71','#1abc9c',
            '#3498db','#9b59b6','#34495e','#e91e63','#00bcd4',
        ];
        return $colors[array_rand($colors)];
    }
}