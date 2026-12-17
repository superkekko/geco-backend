<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\I18n;
use Geco\Support\XlsxWriter;
use MeekroDB;

/**
 * Export Excel (.xlsx) dei timesheet: singolo rapportino (dettaglio) oppure
 * riepilogo di tutti i timesheet visibili all'utente (con giorni lavorati,
 * ferie, permessi, spese e straordinari). I titoli seguono la lingua della richiesta.
 */
class TimesheetExportService
{
    public function __construct(
        private readonly MeekroDB $db,
        private readonly TimesheetService $timesheetService,
    ) {}

    /** @return array{0:string,1:string} [contenuto xlsx, nome file] */
    public function detail(int $id): ?array
    {
        $ts = $this->timesheetService->findById($id);
        if (!$ts) {
            return null;
        }

        $hours = $this->num(array_sum(array_map(fn($d) => (float) $d['ore'], $ts['detail'])));
        $days  = $this->workedDays($ts['detail']);

        $info = [
            [I18n::t('Timesheet'), ''],
            [I18n::t('Utente'), $ts['user_name']],
            [I18n::t('Periodo'), $ts['period']],
            [I18n::t('Stato'), I18n::t((string) $ts['status'])],
            [I18n::t('Ore giornaliere'), (int) $ts['ore_lav']],
            [I18n::t('Giorni lavorati'), $days],
            [I18n::t('Ore totali'), $hours],
            [I18n::t('Spese totali'), $this->num(array_sum(array_map(fn($d) => (float) $d['spese'], $ts['detail'])))],
        ];

        $rows = [[
            I18n::t('Data'), I18n::t('Attività'), I18n::t('Progetto'),
            I18n::t('Ore'), I18n::t('Spese'), I18n::t('Festivo'), I18n::t('Dettagli'),
        ]];
        foreach ($ts['detail'] as $d) {
            $rows[] = [
                $d['data'], I18n::t((string) $d['attivita']), (string) ($d['progetto'] ?? ''),
                (float) $d['ore'], (float) $d['spese'],
                (int) $d['holiday'] === 1 ? I18n::t('Sì') : '', (string) ($d['dettagli'] ?? ''),
            ];
        }

        $exp = [[
            I18n::t('Data'), I18n::t('Attività'), I18n::t('Progetto'),
            I18n::t('Tipo spesa'), I18n::t('Importo'), I18n::t('Note'),
        ]];
        foreach ($ts['expenses'] as $e) {
            $exp[] = [
                $e['data'], I18n::t((string) $e['attivita']), (string) ($e['progetto'] ?? ''),
                (string) $e['expense_type'], (float) $e['value'], (string) ($e['note'] ?? ''),
            ];
        }

        $x = (new XlsxWriter())
            ->addSheet(I18n::t('Riepilogo'), $info)
            ->addSheet(I18n::t('Dettaglio'), $rows)
            ->addSheet(I18n::t('Spese'), $exp);

        $name = 'timesheet_' . $this->slug((string) $ts['user_name']) . '_' . $ts['period'] . '.xlsx';
        return [$x->toString(), $name];
    }

    /** @return array{0:string,1:string} */
    public function summary(array $user, array $filters): array
    {
        $filters['per_page'] = 'all';
        $list = $this->timesheetService->listForUser($user, $filters)['data'];

        // Giorni lavorati e ore totali per timesheet
        $days = $hours = [];
        if ($list) {
            foreach ($this->db->query(
                "SELECT id_timesheet, COUNT(DISTINCT data) AS giorni
                 FROM timesheet_detail
                 WHERE id_timesheet IN %li AND attivita NOT IN %ls AND ore > 0
                 GROUP BY id_timesheet",
                array_column($list, 'id'), ['Ferie', 'Permesso']
            ) as $r) {
                $days[(int) $r['id_timesheet']] = (int) $r['giorni'];
            }
            foreach ($this->db->query(
                'SELECT id_timesheet, SUM(ore) AS ore FROM timesheet_detail WHERE id_timesheet IN %li GROUP BY id_timesheet',
                array_column($list, 'id')
            ) as $r) {
                $hours[(int) $r['id_timesheet']] = (float) $r['ore'];
            }
        }

        $rows = [[
            I18n::t('Periodo'), I18n::t('Utente'), I18n::t('Giorni lavorati'), I18n::t('Ore totali'),
            I18n::t('Ferie (ore)'), I18n::t('Permessi (ore)'), I18n::t('Spese totali'),
            I18n::t('Straordinari (ore)'), I18n::t('Stato'),
        ]];
        foreach ($list as $t) {
            $id = (int) $t['id'];
            $rows[] = [
                $t['period'], $t['user_name'], $days[$id] ?? 0, $hours[$id] ?? 0.0,
                (float) $t['ore_ferie'], (float) $t['ore_permesso'], (float) $t['spese_totali'],
                (float) $t['ore_straordinario'], I18n::t((string) $t['status']),
            ];
        }

        $x = (new XlsxWriter())->addSheet(I18n::t('Riepilogo timesheet'), $rows);
        return [$x->toString(), 'timesheet_' . date('Ymd') . '.xlsx'];
    }

    private function workedDays(array $detail): int
    {
        $set = [];
        foreach ($detail as $d) {
            if (!in_array($d['attivita'], ['Ferie', 'Permesso'], true) && (float) $d['ore'] > 0) {
                $set[$d['data']] = true;
            }
        }
        return count($set);
    }

    private function num(float $v): float|int
    {
        return $v == (int) $v ? (int) $v : round($v, 2);
    }

    private function slug(string $s): string
    {
        $s = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $s) ?: $s) ?? '');
        return trim($s, '-') ?: 'user';
    }
}
