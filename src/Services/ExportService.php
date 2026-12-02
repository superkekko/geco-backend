<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;

/**
 * Export dati in JSON, un tipo per volta. L'operazione è sincrona: la
 * richiesta HTTP esegue le query e restituisce il JSON direttamente, senza
 * coda né file temporanei.
 *
 * Tipi supportati: vedi la costante TYPES.
 */
class ExportService
{
    public const TYPES = [
        'utenti', 'persone', 'clienti', 'offerte', 'fatture',
        'timesheet', 'schedule', 'progetti', 'attivita', 'segnalazioni',
    ];

    public function __construct(
        private readonly MeekroDB $db,
    ) {}

    public function export(string $type, int $companyId): array
    {
        $data = match ($type) {
            'utenti'       => $this->exportUsers($companyId),
            'persone'      => $this->exportEmployees($companyId),
            'clienti'      => $this->exportClients($companyId),
            'offerte'      => $this->exportQuotations($companyId),
            'fatture'      => $this->exportInvoices($companyId),
            'timesheet'    => $this->exportTimesheets($companyId),
            'schedule'     => $this->exportSchedule($companyId),
            'progetti'     => $this->exportProjects($companyId),
            'attivita'     => $this->exportTasks($companyId),
            'segnalazioni' => $this->exportIssues($companyId),
            default        => throw new \InvalidArgumentException("Tipo di export sconosciuto: {$type}"),
        };

        // Rimuove i campi null da ogni riga (JSON più compatto, e più
        // semplice da ri-validare in import).
        return array_map(fn($row) => array_filter($row, fn($v) => $v !== null), $data);
    }

    private function exportUsers(int $companyId): array
    {
        return $this->db->query(
            "SELECT usr_id AS login_id, name, email, gruppo AS `group`, scheduler,
                    sede AS workplace, costo AS daily_cost, ore_lav AS working_hours
             FROM user WHERE company_id = %i",
            $companyId
        );
    }

    private function exportEmployees(int $companyId): array
    {
        $rows = $this->db->query(
            "SELECT id, nominativo AS name, piva, cf, indirizzo AS address, telefono AS phone, mail,
                    usr_id AS login_id, dettagli AS details, status,
                    data_inizio AS start_date, data_fine AS end_date, ral
             FROM employee WHERE company_id = %i",
            $companyId
        );
        foreach ($rows as &$row) {
            $row['note'] = $this->db->query(
                "SELECT nota AS note, tms_upd AS time, utente_upd AS user
                 FROM employee_note WHERE id_employee = %i AND tipo_nota = 'note'",
                $row['id']
            );
        }
        return $rows;
    }

    private function exportClients(int $companyId): array
    {
        $rows = $this->db->query(
            "SELECT id, intestazione AS name, piva, cf, sede AS workplace, telefono AS phone, mail, pec,
                    dettagli AS details, status, assegnatario AS account, supervisor
             FROM client WHERE company_id = %i",
            $companyId
        );
        foreach ($rows as &$row) {
            $row['note'] = $this->db->query(
                "SELECT nota AS note, tms_upd AS time, utente_upd AS user
                 FROM client_note WHERE id_client = %i AND tipo_nota = 'note'",
                $row['id']
            );
            $row['persons'] = $this->db->query(
                "SELECT nominativo AS name, telefono AS phone, mail, posizione AS position, dettagli AS details
                 FROM client_person WHERE client_id = %i",
                $row['id']
            );
        }
        return $rows;
    }

    private function exportQuotations(int $companyId): array
    {
        $rows = $this->db->query(
            "SELECT id, client_id, codice AS code, nome AS name, dettagli AS details, stato AS status,
                    importo AS value, affidabilita AS percentage, assegnatario AS account,
                    data_chiusura AS closing_date
             FROM quotation WHERE company_id = %i",
            $companyId
        );
        foreach ($rows as &$row) {
            $row['note'] = $this->db->query(
                "SELECT nota AS note, tms_upd AS time, utente_upd AS user
                 FROM quotation_note WHERE id_quotation = %i AND tipo_nota = 'note'",
                $row['id']
            );
            $row['activity'] = $this->db->query(
                "SELECT descrizione AS description, data_scadenza AS due_date, completata AS completed
                 FROM quotation_activity WHERE id_quotation = %i",
                $row['id']
            );
        }
        return $rows;
    }

    private function exportInvoices(int $companyId): array
    {
        $rows = $this->db->query(
            "SELECT id, numero AS number, descrizione AS description, client_id, tipo_doc,
                    data_emissione AS sent_date, data_scadenza AS due_date, cond_pagamento, status, note
             FROM invoice WHERE company_id = %i",
            $companyId
        );
        foreach ($rows as &$row) {
            $row['detail'] = $this->db->query(
                "SELECT commessa AS project, codice AS code, descrizione AS description, quantita AS quantity,
                        importo_unitario AS unit_amount, aliquota_iva AS vat_percentage,
                        imponibile AS taxable, imposta AS tax, sconto AS discount
                 FROM invoice_detail WHERE invoice_id = %i",
                $row['id']
            );
        }
        return $rows;
    }

    private function exportTimesheets(int $companyId): array
    {
        $rows = $this->db->query(
            "SELECT id, user_id, cost, period AS year_month, status
             FROM timesheet WHERE company_id = %i",
            $companyId
        );
        foreach ($rows as &$row) {
            $detail = $this->db->query(
                "SELECT id, data AS date, holiday, attivita AS activity, dettagli AS detail,
                        id_project, spese AS expenses, ore AS hours
                 FROM timesheet_detail WHERE id_timesheet = %i",
                $row['id']
            );
            foreach ($detail as &$d) {
                $d['expenses_detail'] = $this->db->query(
                    "SELECT expense_type, value, note FROM timesheet_expenses WHERE timesh_detail_id = %i",
                    $d['id']
                );
            }
            $row['detail'] = $detail;
        }
        return $rows;
    }

    private function exportSchedule(int $companyId): array
    {
        return $this->db->query(
            "SELECT resource, scheduler, data_inizio AS start_date, data_fine AS end_date, project AS project_id
             FROM schedule WHERE company_id = %i",
            $companyId
        );
    }

    private function exportProjects(int $companyId): array
    {
        $rows = $this->db->query(
            "SELECT id, codice AS code, nome AS name, client_id, tipologia AS type, stato AS status,
                    dettagli AS details, data_apertura AS start_date, data_chiusura AS end_date,
                    manager, pmo, venditore AS account, tecnico AS tech_leader, supervisor,
                    avanzamento AS progress, bc_ricavo AS planned_revenue, bc_costo AS planned_cost
             FROM project WHERE company_id = %i",
            $companyId
        );
        foreach ($rows as &$row) {
            $row['note'] = $this->db->query(
                "SELECT nota AS note, tms_upd AS time, utente_upd AS user
                 FROM project_note WHERE id_project = %i AND tipo_nota = 'note'",
                $row['id']
            );
            $row['economics'] = $this->db->query(
                "SELECT codice AS code, voce AS entry, dettagli AS details, tipologia AS type,
                        data AS date, importo AS value
                 FROM project_avanzamento WHERE id_progetto = %i",
                $row['id']
            );
            $row['sprint'] = $this->db->query(
                "SELECT codice AS code, nome AS name, data_chiusura AS end_date, stato AS status
                 FROM sprint WHERE id_progetto = %i",
                $row['id']
            );
        }
        return $rows;
    }

    private function exportTasks(int $companyId): array
    {
        $rows = $this->db->query(
            "SELECT id, codice AS code, nome AS name, dettagli AS details, stato AS status,
                    assegnatario AS assignee, data_inizio AS start_date, data_fine AS end_date,
                    data_completamento AS completion_date, avanzamento AS progress,
                    id_padre AS parent_task, id_progetto AS project_id, id_sprint
             FROM task WHERE company_id = %i",
            $companyId
        );
        foreach ($rows as &$row) {
            $row['note'] = $this->db->query(
                "SELECT nota AS note, tms_upd AS time, utente_upd AS user
                 FROM task_note WHERE id_task = %i AND tipo_nota = 'note'",
                $row['id']
            );
        }
        return $rows;
    }

    private function exportIssues(int $companyId): array
    {
        $rows = $this->db->query(
            "SELECT id, codice AS code, nome AS name, dettagli AS details, data_scadenza AS due_date,
                    data_completamento AS completion_date, stato AS status, assegnatario AS assignee,
                    id_padre AS parent_issue, id_task AS related_task, id_progetto AS project_id, id_sprint
             FROM issue WHERE company_id = %i",
            $companyId
        );
        foreach ($rows as &$row) {
            $row['note'] = $this->db->query(
                "SELECT nota AS note, tms_upd AS time, utente_upd AS user
                 FROM issue_note WHERE id_issue = %i AND tipo_nota = 'note'",
                $row['id']
            );
        }
        return $rows;
    }
}
