<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\Pagination;
use MeekroDB;

class TaskService
{
    public function __construct(
        private readonly MeekroDB      $db,
        private readonly AccessService $accessService,
        private readonly StatusService $statusService,
    ) {}

    public function listForUser(array $user, array $filters = []): array
    {
        $ids = $this->accessService->getAccessibleIds($user['usr_id'], $user['group'], $user['company_id'], 'task');

        if (empty($ids)) {
            return Pagination::empty($filters);
        }

        $where = 'WHERE t.id IN %li';
        $params = [$ids];

        if (!empty($filters['stato'])) {
            $where   .= ' AND t.stato = %s';
            $params[] = $filters['stato'];
        } elseif (!empty($filters['exclude_closed'])) {
            // Nasconde di default i task completati; ignorato se e' stato
            // scelto uno stato specifico (sopra).
            $where   .= ' AND t.stato NOT IN %ls';
            $params[] = [$this->statusService->final((int) $user['company_id'], 'task')];
        }
        if (!empty($filters['assegnatario'])) {
            $where   .= ' AND t.assegnatario = %s';
            $params[] = $filters['assegnatario'];
        }
        if (!empty($filters['id_progetto'])) {
            $where   .= ' AND t.id_progetto = %i';
            $params[] = (int) $filters['id_progetto'];
        }
        if (!empty($filters['q'])) {
            $where   .= ' AND (t.codice LIKE %ss OR t.nome LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM task t LEFT JOIN project p ON p.id = t.id_progetto $where",
            ...$params
        );

        $rows = $this->db->query(
            "SELECT t.id, t.codice, t.nome, t.stato, t.assegnatario,
                    (SELECT u.name FROM user u WHERE u.usr_id = t.assegnatario) AS assegnatario_nome,
                    t.data_inizio, t.data_fine, t.data_completamento,
                    t.avanzamento, t.milestone,
                    t.id_progetto, t.id_padre, t.is_padre, t.id_sprint,
                    p.codice AS prj_codice, p.nome AS prj_nome
             FROM task t
             LEFT JOIN project p ON p.id = t.id_progetto
             $where
             ORDER BY t.data_fine ASC
             $limitSql",
            ...[...$params, ...$limitParams]
        );

        return ['data' => $rows, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    public function listByProject(int $projectId, array $user): array
    {
        return $this->db->query(
            'SELECT * FROM task WHERE id_progetto = %i AND company_id = %i ORDER BY data_inizio ASC',
            $projectId, $user['company_id']
        );
    }

    public function findById(int $id, int $companyId): ?array
    {
        $task = $this->db->queryFirstRow(
            'SELECT t.*, ua.name AS assegnatario_nome
             FROM task t
             LEFT JOIN user ua ON ua.usr_id = t.assegnatario
             WHERE t.id = %i AND t.company_id = %i',
            $id, $companyId
        );

        if (!$task) {
            return null;
        }

        // Dati correlati
        $task['subtasks']    = $this->db->query('SELECT * FROM task WHERE id_padre = %i', $id);
        $task['issues']      = $this->db->query('SELECT * FROM issue WHERE id_task = %i', $id);
        $task['sprint']      = $task['id_sprint']
            ? $this->db->queryFirstRow('SELECT * FROM sprint WHERE id = %i', $task['id_sprint'])
            : null;
        $task['notes']       = $this->db->query(
            'SELECT n.*, u.name AS user_name FROM task_note n
             JOIN user u ON u.usr_id = n.utente_ins
             WHERE n.id_task = %i ORDER BY n.tms_ins DESC',
            $id
        );
        $task['files']       = $this->db->query(
            "SELECT * FROM files WHERE reference = 'task' AND id_reference = %i AND deleted = 0",
            $id
        );
        $task['project']     = $this->db->queryFirstRow(
            'SELECT id, codice, nome FROM project WHERE id = %i',
            $task['id_progetto']
        );

        return $task;
    }

    public function create(array $data, array $user): ?array
    {
        $codice = $this->generateCode((int)($data['id_progetto'] ?? 0));

        $this->db->insert('task', [
            'codice'       => $codice,
            'nome'         => trim($data['nome']),
            'assegnatario' => $data['assegnatario'] ?? null,
            'dettagli'     => $data['dettagli'] ?? null,
            'stato'        => $data['stato'] ?? $this->statusService->initial((int) $user['company_id'], 'task'),
            'is_padre'     => 0,
            'id_padre'     => (int)($data['id_padre'] ?? 0),
            'id_progetto'  => (int)($data['id_progetto'] ?? 0),
            'id_sprint'    => $this->nullableInt($data['id_sprint'] ?? null),
            'data_inizio'  => $this->nullableDate($data['data_inizio'] ?? null),
            'data_fine'    => $this->nullableDate($data['data_fine'] ?? null),
            'avanzamento'  => (int)($data['avanzamento'] ?? 0),
            'milestone'    => $this->nullableInt($data['milestone'] ?? null),
            'depend'       => $data['depend'] ?? null,
            'company_id'   => $user['company_id'],
            'utente_ins'   => $user['usr_id'],
            'utente_upd'   => $user['usr_id'],
        ]);

        $newId = $this->db->insertId();

        // Se ha un padre, aggiorna is_padre del task padre
        if (!empty($data['id_padre']) && (int)$data['id_padre'] > 0) {
            $this->db->update('task', ['is_padre' => 1], 'id=%i', (int)$data['id_padre']);
        }

        return $this->findById((int)$newId, $user['company_id']);
    }

    public function update(int $id, array $data, array $user): ?array
    {
        $old = $this->db->queryFirstRow('SELECT * FROM task WHERE id = %i', $id);
        if (!$old) {
            return null;
        }

        $fields = array_filter([
            'nome'         => $data['nome']         ?? null,
            'assegnatario' => $data['assegnatario'] ?? null,
            'dettagli'     => $data['dettagli']     ?? null,
            'id_padre'     => isset($data['id_padre'])    ? (int)$data['id_padre'] : null,
            'id_progetto'  => isset($data['id_progetto']) ? (int)$data['id_progetto'] : null,
            'id_sprint'    => isset($data['id_sprint'])   ? $this->nullableInt($data['id_sprint']) : null,
            'data_inizio'  => isset($data['data_inizio']) ? $this->nullableDate($data['data_inizio']) : null,
            'data_fine'    => isset($data['data_fine'])   ? $this->nullableDate($data['data_fine']) : null,
            'avanzamento'  => isset($data['avanzamento']) ? (int)$data['avanzamento'] : null,
            'milestone'    => isset($data['milestone'])   ? $this->nullableInt($data['milestone']) : null,
            'depend'       => $data['depend']   ?? null,
            'utente_upd'   => $user['usr_id'],
        ], fn($v) => $v !== null);

        // Aggiornamento stato con logica speciale
        if (!empty($data['stato'])) {
            $fields['stato'] = $data['stato'];
            // Se si chiude il task, setta data_completamento e avanzamento 100
            if ($data['stato'] === $this->statusService->final((int) $user['company_id'], 'task')) {
                $fields['data_completamento'] = date('Y-m-d');
                $fields['avanzamento']        = 100;
            }
        }

        if (!empty($fields)) {
            $this->db->update('task', $fields, 'id=%i', $id);
        }

        // Gestione is_padre: se il task padre è cambiato, aggiorna entrambi
        $newPadre = (int)($data['id_padre'] ?? $old['id_padre']);
        if ($newPadre !== (int)$old['id_padre']) {
            // Rimuovi is_padre dal vecchio padre se non ha più figli
            $count = $this->db->queryFirstField(
                'SELECT COUNT(id) FROM task WHERE id_padre = %i AND id != %i',
                $old['id_padre'], $id
            );
            if ($count == 0) {
                $this->db->update('task', ['is_padre' => 0], 'id=%i', $old['id_padre']);
            }
            if ($newPadre > 0) {
                $this->db->update('task', ['is_padre' => 1], 'id=%i', $newPadre);
            }
        }

        return $this->findById($id, $user['company_id']);
    }

    public function delete(int $id, array $user): void
    {
        $task = $this->db->queryFirstRow('SELECT * FROM task WHERE id = %i', $id);
        if (!$task) {
            return;
        }
        // Aggiorna is_padre del padre se non ha più altri figli
        if ($task['id_padre'] > 0) {
            $count = $this->db->queryFirstField(
                'SELECT COUNT(id) FROM task WHERE id_padre = %i AND id != %i',
                $task['id_padre'], $id
            );
            if ($count == 0) {
                $this->db->update('task', ['is_padre' => 0], 'id=%i', $task['id_padre']);
            }
        }
        $this->db->delete('task', 'id=%i', $id);
    }

    public function addNote(int $taskId, string $nota, array $user): array
    {
        $this->db->insert('task_note', [
            'id_task'    => $taskId,
            'nota'       => $nota,
            'tipo_nota'  => 'note',
            'utente_ins' => $user['usr_id'],
            'utente_upd' => $user['usr_id'],
        ]);
        return $this->db->queryFirstRow(
            'SELECT n.*, u.name AS user_name FROM task_note n
             JOIN user u ON u.usr_id = n.utente_ins WHERE n.id = %i',
            $this->db->insertId()
        );
    }

    /**
     * Modifica una nota solo se l'ha inserita l'utente stesso.
     * Ritorna false se la nota esiste ma è di un altro utente.
     */
    public function editNote(int $parentId, int $noteId, string $nota, array $user): bool
    {
        $author = $this->db->queryFirstField('SELECT utente_ins FROM task_note WHERE id = %i AND id_task = %i', $noteId, $parentId);
        if ($author !== null && $author !== $user['usr_id']) {
            return false;
        }
        $this->db->update('task_note', [
            'nota'       => $nota,
            'utente_upd' => $user['usr_id'],
        ], 'id=%i AND id_task=%i', $noteId, $parentId);
        return true;
    }

    /**
     * Elimina una nota solo se l'ha inserita l'utente stesso (anche gli Admin non cancellano le note altrui).
     * Ritorna false se la nota esiste ma è di un altro utente.
     */
    public function deleteNote(int $parentId, int $noteId, array $user): bool
    {
        $author = $this->db->queryFirstField('SELECT utente_ins FROM task_note WHERE id = %i AND id_task = %i', $noteId, $parentId);
        if ($author === null) {
            return true; // già assente: l'eliminazione è idempotente
        }
        if ($author !== $user['usr_id']) {
            return false;
        }
        $this->db->delete('task_note', 'id=%i AND id_task=%i', $noteId, $parentId);
        return true;
    }

    public function addWatcher(int $taskId, string $username, array $user): void
    {
        $task = $this->db->queryFirstRow('SELECT codice FROM task WHERE id = %i', $taskId);
        if (!$task) return;

        $exists = $this->db->queryFirstField(
            "SELECT id FROM watcher WHERE company_id = %i AND tipo = 'task' AND codice = %s AND username = %s",
            $user['company_id'], $task['codice'], $username
        );
        if (!$exists) {
            $this->db->insert('watcher', [
                'company_id' => $user['company_id'],
                'tipo'       => 'task',
                'codice'     => $task['codice'],
                'username'   => $username,
                'editabile'  => 1,
                'utente_ins' => $user['usr_id'],
                'utente_upd' => $user['usr_id'],
            ]);
        }
    }

    public function removeWatcher(int $taskId, string $username, array $user): void
    {
        $task = $this->db->queryFirstRow('SELECT codice FROM task WHERE id = %i', $taskId);
        if (!$task) return;

        $this->db->query(
            "DELETE FROM watcher WHERE company_id = %i AND tipo = 'task' AND codice = %s AND username = %s",
            $user['company_id'], $task['codice'], $username
        );
    }

    public function validate(array $data, bool $isUpdate = false, ?int $companyId = null): array
    {
        $errors = [];
        if ($companyId !== null && !empty($data['stato']) && !$this->statusService->isValid($companyId, 'task', (string) $data['stato'])) {
            $errors[] = 'Stato non valido';
        }
        if (!$isUpdate && empty($data['nome'])) {
            $errors[] = 'Il nome è obbligatorio';
        }
        if (!$isUpdate && empty($data['id_progetto'])) {
            $errors[] = 'Il progetto è obbligatorio';
        }
        if (isset($data['avanzamento'])) {
            $v = (int)$data['avanzamento'];
            if ($v < 0 || $v > 100) {
                $errors[] = 'L\'avanzamento deve essere tra 0 e 100';
            }
        }
        if (!empty($data['data_inizio']) && !empty($data['data_fine'])) {
            if ($data['data_inizio'] > $data['data_fine']) {
                $errors[] = 'La data di inizio non può essere successiva alla data di fine';
            }
        }
        return $errors;
    }

    private function generateCode(int $projectId): string
    {
        $prj = $this->db->queryFirstRow('SELECT codice FROM project WHERE id = %i', $projectId);
        $prefix = $prj ? strtoupper($prj['codice']) . '-T-' : 'T-';
        $last = $this->db->queryFirstField(
            "SELECT MAX(CAST(SUBSTRING_INDEX(codice, '-', -1) AS UNSIGNED))
             FROM task WHERE id_progetto = %i",
            $projectId
        );
        return $prefix . str_pad((string)(((int)$last) + 1), 4, '0', STR_PAD_LEFT);
    }

    private function nullableInt(mixed $v): ?int
    {
        return ($v === null || $v === '' || $v === 'null') ? null : (int)$v;
    }

    private function nullableDate(mixed $v): ?string
    {
        return ($v === null || $v === '' || $v === '0000-00-00') ? null : (string)$v;
    }
}