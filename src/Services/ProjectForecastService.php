<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;

/**
 * Costi e ricavi "previsionali" (futuri, inseriti a mano) sui progetti.
 *
 * Non usano una tabella dedicata: vivono nella stessa project_avanzamento già
 * letta da ProjectService::getEconomics() per il consolidato, distinti dalle
 * righe "vere" così:
 *   - ricavo previsionale: tipologia = 'ricavi' (mai scritta altrove — le
 *     fatture vere usano tipologia 'fatture', vedi
 *     InvoiceService::bookRevenueOnProjects())
 *   - costo previsionale:  tipologia = 'costi' con rapportino = 0 (i costi
 *     veri, generati da un timesheet approvato, hanno sempre rapportino = 1)
 * Per questo un previsionale può avere SOLO data futura: è la regola che lo
 * distingue da una riga vera fin dalla creazione (vedi validate()), non solo
 * una convenzione di lettura.
 *
 * Ogni company decide autonomamente in che giorno del mese ripulire i
 * previsionali ormai scaduti (company.forecast_purge_day) — vedi purgeDue(),
 * chiamata dal job cron 'purge-project-forecasts' (schedulato per girare
 * ogni giorno: è la funzione stessa a decidere per quali company è "il
 * giorno giusto"). "Scaduti" = riferiti a un mese ormai passato — per quel
 * mese le fatture/i rapportini reali dovrebbero già esserci, quindi il
 * previsionale è superato e va tolto per non sporcare i totali; i
 * previsionali del mese corrente o di mesi futuri non vengono toccati.
 */
class ProjectForecastService
{
    // Condizione SQL che identifica una riga previsionale in project_avanzamento.
    private const FORECAST_WHERE = "(tipologia = 'ricavi' OR (tipologia = 'costi' AND rapportino = 0))";

    public function __construct(
        private readonly MeekroDB $db,
    ) {}

    public function listForProject(int $projectId): array
    {
        return $this->db->query(
            "SELECT * FROM project_avanzamento
             WHERE id_progetto = %i AND " . self::FORECAST_WHERE . "
             ORDER BY data ASC, id ASC",
            $projectId
        );
    }

    // Totali per la card "Previsionale" di ProjectService::getEconomics().
    // Con $upTo (Y-m-d) considera solo le voci con data fino a quel giorno incluso
    // (es. fine anno corrente per il margine EoY).
    public function totalsForProject(int $projectId, ?string $upTo = null): array
    {
        $dateSql = $upTo !== null ? ' AND data <= %s' : '';
        $extra   = $upTo !== null ? [$upTo] : [];
        $ricavo = (float) $this->db->queryFirstField(
            "SELECT COALESCE(SUM(importo),0) FROM project_avanzamento
             WHERE id_progetto = %i AND tipologia = 'ricavi'" . $dateSql,
            $projectId, ...$extra
        );
        $costo = (float) $this->db->queryFirstField(
            "SELECT COALESCE(SUM(importo),0) FROM project_avanzamento
             WHERE id_progetto = %i AND tipologia = 'costi' AND rapportino = 0" . $dateSql,
            $projectId, ...$extra
        );

        // I costi (previsionali come quelli veri) sono salvati con importo
        // negativo, vedi create() qui sotto: normalizzo il segno per l'esposizione.
        return ['costo' => abs($costo), 'ricavo' => $ricavo];
    }

    // Ricavi/costi previsionali raggruppati per mese (ordinati), usati da
    // ProjectService::getEconomics() per proseguire il trend cumulato del
    // grafico "Andamento" oltre l'ultimo mese reale.
    public function monthlyForProject(int $projectId): array
    {
        $rows = $this->db->query(
            "SELECT DATE_FORMAT(data, '%%Y-%%m') AS mese, tipologia, SUM(importo) AS totale
             FROM project_avanzamento
             WHERE id_progetto = %i AND " . self::FORECAST_WHERE . "
             GROUP BY mese, tipologia
             ORDER BY mese ASC",
            $projectId
        );

        $months = [];
        foreach ($rows as $row) {
            $months[$row['mese']] ??= ['ricavi' => 0.0, 'costi' => 0.0];
            if ($row['tipologia'] === 'ricavi') {
                $months[$row['mese']]['ricavi'] += (float) $row['totale'];
            } else {
                $months[$row['mese']]['costi'] += abs((float) $row['totale']);
            }
        }
        ksort($months);

        return $months;
    }

    public function validate(array $data): array
    {
        $errors = [];

        if (empty($data['tipologia']) || !in_array($data['tipologia'], ['costo', 'ricavo'], true)) {
            $errors[] = "La tipologia deve essere 'costo' o 'ricavo'";
        }
        if (!isset($data['importo']) || !is_numeric($data['importo']) || (float) $data['importo'] <= 0) {
            $errors[] = "L'importo deve essere un numero maggiore di zero";
        }
        if (empty($data['data']) || !strtotime($data['data'])) {
            $errors[] = 'La data prevista è obbligatoria';
        } elseif (strtotime((string) $data['data']) <= strtotime('today')) {
            // Non è solo una convenzione: per i costi (tipologia='costi',
            // rapportino=0) è l'unica cosa che, in lettura, distingue con
            // certezza un previsionale da una riga reale malformata.
            $errors[] = 'Un previsionale può avere solo data futura';
        }

        return $errors;
    }

    public function create(int $projectId, array $data, array $user): array
    {
        $isRicavo = $data['tipologia'] === 'ricavo';

        $this->db->insert('project_avanzamento', [
            'id_progetto' => $projectId,
            'tipologia'   => $isRicavo ? 'ricavi' : 'costi',
            'rapportino'  => 0,
            'data'        => $data['data'],
            'importo'     => $isRicavo ? abs((float) $data['importo']) : -abs((float) $data['importo']),
            'voce'        => $this->nullableStr($data['descrizione'] ?? null),
            'utente_ins'  => $user['usr_id'],
            'utente_upd'  => $user['usr_id'],
        ]);

        return $this->listForProject($projectId);
    }

    public function delete(int $id, int $projectId): array
    {
        // FORECAST_WHERE impedisce di cancellare per errore una riga "vera"
        // (fattura/rapportino) passando da questo endpoint.
        $this->db->query(
            "DELETE FROM project_avanzamento WHERE id = %i AND id_progetto = %i AND " . self::FORECAST_WHERE,
            $id, $projectId
        );

        return $this->listForProject($projectId);
    }

    // ---------------------------------------------------------------
    // Job cron giornaliero (vedi CronService::jobRegistry()): per ogni
    // company il cui forecast_purge_day coincide con "oggi", cancella i
    // previsionali riferiti a mesi ormai passati — non quelli del mese
    // corrente o di mesi futuri.
    // ---------------------------------------------------------------
    public function purgeDue(): array
    {
        $today = (int) date('j'); // giorno del mese, 1-31

        $companies = $this->db->query(
            "SELECT id, name FROM company WHERE forecast_purge_day = %i AND stato = 'Attiva'",
            $today
        );

        $totalDeleted = 0;
        $companyNames = [];
        foreach ($companies as $company) {
            $deleted = $this->db->query(
                "DELETE pa FROM project_avanzamento pa
                 JOIN project p ON p.id = pa.id_progetto
                 WHERE p.company_id = %i
                   AND " . self::FORECAST_WHERE . "
                   AND pa.data < %s",
                $company['id'],
                date('Y-m-01') // primo giorno del mese corrente: tutto ciò che è prima è "mese passato"
            );
            if ($deleted > 0) {
                $totalDeleted += $deleted;
                $companyNames[] = $company['name'];
            }
        }

        return ['deleted' => $totalDeleted, 'companies' => $companyNames];
    }

    private function nullableStr(mixed $v): ?string
    {
        return ($v === null || $v === '') ? null : (string) $v;
    }
}