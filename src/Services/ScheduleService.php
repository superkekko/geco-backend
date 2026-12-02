<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;

class ScheduleService
{
    public function __construct(
        private readonly MeekroDB      $db,
        private readonly AccessService $accessService,
    ) {}

    // ---------------------------------------------------------------
    // Pianificazione visibile all'utente, raggruppata per riga risorsa
    // (formato adatto a componenti gantt/scheduler sul frontend)
    // ---------------------------------------------------------------
    public function viewForUser(array $user): array
    {
        $ids = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'schedule'
        );

        $resources = [];
        $schedule  = [];

        if (!empty($ids)) {
            $schedule = $this->db->query(
                "SELECT s.id, s.resource, s.scheduler, s.data_inizio, s.data_fine, s.project,
                        p.codice AS prj_code, p.id AS prj_id, p.colore
                 FROM schedule s
                 JOIN project p ON p.id = s.project
                 WHERE s.id IN %li
                 ORDER BY s.resource",
                $ids
            );

            $resources = $this->db->queryFirstColumn(
                'SELECT resource FROM schedule WHERE id IN %li GROUP BY resource ORDER BY resource',
                $ids
            );

            foreach ($schedule as &$row) {
                $row['row'] = array_search($row['resource'], $resources, true) + 1;
            }
            unset($row);
        }

        // Risorse (utenti) assegnabili alla pianificazione
        $resourceIds = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'schedule-resource'
        );
        $scheduleResources = empty($resourceIds) ? [] : $this->db->query(
            'SELECT id, usr_id, name FROM user WHERE id IN %li', $resourceIds
        );

        // Progetti aperti della company, per la modale di pianificazione
        $projects = $this->db->query(
            "SELECT p.*, (SELECT intestazione FROM client c WHERE c.id = p.client_id) AS cliente
             FROM project p
             WHERE p.stato <> %s AND p.company_id = %i",
            'chiuso', $user['company_id']
        );

        return [
            'schedule'          => $schedule,
            'resource'          => $resources,
            'schedule_resource' => $scheduleResources,
            'projects'          => $projects,
        ];
    }

    // ---------------------------------------------------------------
    // Crea una nuova pianificazione
    // ---------------------------------------------------------------
    public function create(array $data, array $user): array
    {
        $this->db->insert('schedule', [
            'resource'    => $data['resource'],
            'scheduler'   => $user['name'] ?? $user['usr_id'],
            'data_inizio' => $data['data_inizio'],
            'data_fine'   => $data['data_fine'],
            'project'     => $data['project'],
            'company_id'  => $user['company_id'],
            'utente_ins'  => $user['usr_id'],
            'utente_upd'  => $user['usr_id'],
        ]);

        return $this->db->queryFirstRow('SELECT * FROM schedule WHERE id = %i', $this->db->insertId());
    }

    // ---------------------------------------------------------------
    // Aggiorna una pianificazione esistente
    // ---------------------------------------------------------------
    public function update(int $id, array $data, array $user): ?array
    {
        $fields = array_filter([
            'resource'    => $this->nullableStr($data['resource']    ?? null),
            'data_inizio' => $this->nullableStr($data['data_inizio'] ?? null),
            'data_fine'   => $this->nullableStr($data['data_fine']   ?? null),
            'project'     => $this->nullableStr($data['project']     ?? null),
        ], fn($v) => $v !== null);

        if (!empty($fields)) {
            $fields['utente_upd'] = $user['usr_id'];
            $this->db->update('schedule', $fields, 'id=%i', $id);
        }

        return $this->db->queryFirstRow('SELECT * FROM schedule WHERE id = %i', $id) ?: null;
    }

    // ---------------------------------------------------------------
    // Elimina una pianificazione
    // ---------------------------------------------------------------
    public function delete(int $id): void
    {
        $this->db->delete('schedule', 'id=%i', $id);
    }

    // ---------------------------------------------------------------
    // Validazione
    // ---------------------------------------------------------------
    public function validate(array $data, bool $isUpdate = false): array
    {
        $errors = [];

        if (!$isUpdate) {
            foreach (['resource', 'data_inizio', 'data_fine', 'project'] as $required) {
                if (empty($data[$required])) {
                    $errors[] = "Il campo '$required' è obbligatorio";
                }
            }
        }

        if (!empty($data['data_inizio']) && !empty($data['data_fine']) && $data['data_inizio'] > $data['data_fine']) {
            $errors[] = 'La data di inizio non può essere successiva alla data di fine';
        }

        return $errors;
    }

    private function nullableStr(mixed $v): ?string
    {
        if ($v === null || $v === '' || $v === 'undefined' || $v === 'null') {
            return null;
        }
        return (string) $v;
    }
}
