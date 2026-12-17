<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\Pagination;
use MeekroDB;

class IssueService
{
    public function __construct(
        private readonly MeekroDB      $db,
        private readonly AccessService $accessService,
        private readonly StatusService $statusService,
    ) {}

    // ---------------------------------------------------------------
    // Lista issue accessibili all'utente con filtri opzionali
    // ---------------------------------------------------------------
    public function listForUser(array $user, array $filters = []): array
    {
        $ids = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'issue'
        );

        if (empty($ids)) {
            return Pagination::empty($filters);
        }

        $where    = 'WHERE i.id IN %li';
        $params   = [$ids];

        if (!empty($filters['stato'])) {
            $where   .= ' AND i.stato = %s';
            $params[] = $filters['stato'];
        } elseif (!empty($filters['exclude_closed'])) {
            // Nasconde di default le issue chiuse; ignorato se e' stato
            // scelto uno stato specifico (sopra).
            $where   .= ' AND i.stato NOT IN %ls';
            $params[] = [$this->statusService->final((int) $user['company_id'], 'issue')];
        }
        if (!empty($filters['assegnatario'])) {
            $where   .= ' AND i.assegnatario = %s';
            $params[] = $filters['assegnatario'];
        }
        if (!empty($filters['id_progetto'])) {
            $where   .= ' AND i.id_progetto = %i';
            $params[] = (int) $filters['id_progetto'];
        }
        if (!empty($filters['id_task'])) {
            $where   .= ' AND i.id_task = %i';
            $params[] = (int) $filters['id_task'];
        }
        if (!empty($filters['q'])) {
            $where   .= ' AND (i.codice LIKE %ss OR i.nome LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM issue i
             LEFT JOIN project p ON p.id = i.id_progetto
             LEFT JOIN task    t ON t.id = i.id_task
             $where",
            ...$params
        );

        $rows = $this->db->query(
            "SELECT i.id, i.codice, i.nome, i.stato, i.assegnatario,
                    (SELECT u.name FROM user u WHERE u.usr_id = i.assegnatario) AS assegnatario_nome,
                    i.data_scadenza, i.data_completamento,
                    i.id_progetto, i.id_task, i.id_padre, i.id_sprint,
                    p.codice AS prj_codice, p.nome AS prj_nome,
                    t.codice AS task_codice, t.nome AS task_nome
             FROM issue i
             LEFT JOIN project p ON p.id = i.id_progetto
             LEFT JOIN task    t ON t.id = i.id_task
             $where
             ORDER BY i.data_scadenza ASC, i.id DESC
             $limitSql",
            ...[...$params, ...$limitParams]
        );

        return ['data' => $rows, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    // ---------------------------------------------------------------
    // Dettaglio singola issue con tutti i dati correlati
    // ---------------------------------------------------------------
    public function findById(int $id, int $companyId): ?array
    {
        $issue = $this->db->queryFirstRow(
            'SELECT i.*, ua.name AS assegnatario_nome
             FROM issue i
             LEFT JOIN user ua ON ua.usr_id = i.assegnatario
             WHERE i.id = %i AND i.company_id = %i',
            $id, $companyId
        );

        if (!$issue) {
            return null;
        }

        $issue['project']    = $this->db->queryFirstRow(
            'SELECT p.*, c.intestazione AS cliente
             FROM project p LEFT JOIN client c ON c.id = p.client_id
             WHERE p.id = %i',
            $issue['id_progetto']
        );
        $issue['task']       = $issue['id_task']
            ? $this->db->queryFirstRow('SELECT id, codice, nome, stato FROM task WHERE id = %i', $issue['id_task'])
            : null;
        $issue['padre']      = $issue['id_padre']
            ? $this->db->queryFirstRow('SELECT id, codice, nome FROM issue WHERE id = %i', $issue['id_padre'])
            : null;
        $issue['subissues']  = $this->db->query(
            'SELECT id, codice, nome, stato, assegnatario FROM issue WHERE id_padre = %i',
            $id
        );
        $issue['sprint']     = $issue['id_sprint']
            ? $this->db->queryFirstRow('SELECT * FROM sprint WHERE id = %i', $issue['id_sprint'])
            : null;
        $issue['notes']      = $this->db->query(
            'SELECT n.*, u.name AS user_name, u.image_name
             FROM issue_note n
             JOIN user u ON u.usr_id = n.utente_ins
             WHERE n.id_issue = %i
             ORDER BY n.tms_ins DESC',
            $id
        );
        $issue['files']      = $this->db->query(
            "SELECT * FROM files WHERE reference = 'issue' AND id_reference = %i AND deleted = 0",
            $id
        );

        return $issue;
    }

    // ---------------------------------------------------------------
    // Crea una nuova issue
    // ---------------------------------------------------------------
    public function create(array $data, array $user): ?array
    {
        $codice = $this->generateCode((int)($data['id_progetto'] ?? 0));

        $this->db->insert('issue', [
            'codice'        => $codice,
            'nome'          => trim($data['nome']),
            'assegnatario'  => $data['assegnatario']  ?? null,
            'dettagli'      => $data['dettagli']      ?? null,
            'stato'         => $data['stato']         ?? $this->statusService->initial((int) $user['company_id'], 'issue'),
            'id_progetto'   => (int)($data['id_progetto'] ?? 0),
            'id_task'       => $this->nullableInt($data['id_task']    ?? null),
            'id_padre'      => $this->nullableInt($data['id_padre']   ?? null),
            'id_sprint'     => $this->nullableInt($data['id_sprint']  ?? null),
            'data_scadenza' => $this->nullableDate($data['data_scadenza'] ?? null),
            'company_id'    => $user['company_id'],
            'utente_ins'    => $user['usr_id'],
            'utente_upd'    => $user['usr_id'],
        ]);

        return $this->findById((int)$this->db->insertId(), $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Aggiorna una issue (dati base o solo stato)
    // ---------------------------------------------------------------
    public function update(int $id, array $data, array $user): ?array
    {
        $old = $this->db->queryFirstRow('SELECT * FROM issue WHERE id = %i', $id);
        if (!$old) {
            return null;
        }

        $fields = [];

        // Aggiornamento stato con logica chiusura
        if (isset($data['stato'])) {
            $fields['stato'] = $data['stato'];
            $statusFinal     = $this->statusService->final((int) $user['company_id'], 'issue');
            if ($data['stato'] === $statusFinal) {
                $fields['data_completamento'] = date('Y-m-d');
            }
        }

        // Campi base
        foreach (['nome','assegnatario','dettagli','id_progetto','id_task','id_padre','id_sprint','data_scadenza'] as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $fields[$key] = match($key) {
                'id_progetto','id_task','id_padre','id_sprint' => $this->nullableInt($data[$key]),
                'data_scadenza'                                => $this->nullableDate($data[$key]),
                default                                        => $data[$key],
            };
        }

        $fields['utente_upd'] = $user['usr_id'];

        if (!empty($fields)) {
            $this->db->update('issue', $fields, 'id=%i', $id);
        }

        // Se l'assegnatario è cambiato, inserisci nota automatica
        if (isset($data['assegnatario']) && $old['assegnatario'] !== $data['assegnatario']) {
            $this->addAutoNote(
                $id,
                "Riassegnata da **{$old['assegnatario']}** a **{$data['assegnatario']}**",
                $user
            );
        }

        return $this->findById($id, $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Verifica se la issue è eliminabile (no sub-issue collegate)
    // ---------------------------------------------------------------
    public function canDelete(int $id): bool
    {
        $count = (int) $this->db->queryFirstField(
            'SELECT COUNT(id) FROM issue WHERE id_padre = %i',
            $id
        );
        return $count === 0;
    }

    // ---------------------------------------------------------------
    // Elimina una issue
    // ---------------------------------------------------------------
    public function delete(int $id): void
    {
        $this->db->delete('issue_note', 'id_issue=%i', $id);
        $this->db->query(
            "UPDATE files SET deleted = 1 WHERE reference = 'issue' AND id_reference = %i",
            $id
        );
        $this->db->delete('issue', 'id=%i', $id);
    }

    // ---------------------------------------------------------------
    // Note
    // ---------------------------------------------------------------
    public function addNote(int $issueId, string $nota, array $user): array
    {
        $this->db->insert('issue_note', [
            'id_issue'   => $issueId,
            'nota'       => $nota,
            'tipo_nota'  => 'note',
            'utente_ins' => $user['usr_id'],
            'utente_upd' => $user['usr_id'],
        ]);

        return $this->db->queryFirstRow(
            'SELECT n.*, u.name AS user_name, u.image_name
             FROM issue_note n
             JOIN user u ON u.usr_id = n.utente_ins
             WHERE n.id = %i',
            $this->db->insertId()
        );
    }

    /**
     * Modifica una nota solo se l'ha inserita l'utente stesso.
     * Ritorna false se la nota esiste ma è di un altro utente.
     */
    public function editNote(int $parentId, int $noteId, string $nota, array $user): bool
    {
        $author = $this->db->queryFirstField('SELECT utente_ins FROM issue_note WHERE id = %i AND id_issue = %i', $noteId, $parentId);
        if ($author !== null && $author !== $user['usr_id']) {
            return false;
        }
        $this->db->update('issue_note', [
            'nota'       => $nota,
            'tipo_nota'  => 'note',
            'utente_upd' => $user['usr_id'],
        ], 'id=%i AND id_issue=%i', $noteId, $parentId);
        return true;
    }

    /**
     * Elimina una nota solo se l'ha inserita l'utente stesso (anche gli Admin non cancellano le note altrui).
     * Ritorna false se la nota esiste ma è di un altro utente.
     */
    public function deleteNote(int $parentId, int $noteId, array $user): bool
    {
        $author = $this->db->queryFirstField('SELECT utente_ins FROM issue_note WHERE id = %i AND id_issue = %i', $noteId, $parentId);
        if ($author === null) {
            return true; // già assente: l'eliminazione è idempotente
        }
        if ($author !== $user['usr_id']) {
            return false;
        }
        $this->db->delete('issue_note', 'id=%i AND id_issue=%i', $noteId, $parentId);
        return true;
    }

    // ---------------------------------------------------------------
    // Watcher
    // ---------------------------------------------------------------
    public function addWatcher(int $issueId, string $username, array $user): void
    {
        $issue = $this->db->queryFirstRow('SELECT * FROM issue WHERE id = %i', $issueId);
        if (!$issue) {
            return;
        }

        $exists = $this->db->queryFirstField(
            "SELECT id FROM watcher WHERE company_id = %i AND tipo = 'issue' AND codice = %s AND username = %s",
            $user['company_id'], $issue['codice'], $username
        );

        if (!$exists) {
            $this->db->insert('watcher', [
                'company_id' => $user['company_id'],
                'tipo'       => 'issue',
                'codice'     => $issue['codice'],
                'username'   => $username,
                'editabile'  => 1,
                'utente_ins' => $user['usr_id'],
                'utente_upd' => $user['usr_id'],
            ]);
        }
    }

    public function removeWatcher(int $issueId, string $username, array $user): void
    {
        $issue = $this->db->queryFirstRow('SELECT codice FROM issue WHERE id = %i', $issueId);
        if (!$issue) {
            return;
        }

        $this->db->query(
            "DELETE FROM watcher WHERE company_id = %i AND tipo = 'issue' AND codice = %s AND username = %s",
            $user['company_id'], $issue['codice'], $username
        );
    }

    // ---------------------------------------------------------------
    // Validazione
    // ---------------------------------------------------------------
    public function validate(array $data, bool $isUpdate = false, ?int $companyId = null): array
    {
        $errors = [];
        if ($companyId !== null && !empty($data['stato']) && !$this->statusService->isValid($companyId, 'issue', (string) $data['stato'])) {
            $errors[] = 'Stato non valido';
        }

        if (!$isUpdate) {
            if (empty($data['nome'])) {
                $errors[] = 'Il nome è obbligatorio';
            }
            if (empty($data['id_progetto'])) {
                $errors[] = 'Il progetto è obbligatorio';
            }
        }

        if (!empty($data['data_scadenza']) && !strtotime($data['data_scadenza'])) {
            $errors[] = 'Data scadenza non valida';
        }

        return $errors;
    }

    // ---------------------------------------------------------------
    // Helpers privati
    // ---------------------------------------------------------------

    private function generateCode(int $projectId): string
    {
        $prj    = $this->db->queryFirstRow('SELECT codice FROM project WHERE id = %i', $projectId);
        $prefix = $prj ? strtoupper($prj['codice']) . '-I-' : 'I-';
        $last   = (int) $this->db->queryFirstField(
            "SELECT MAX(CAST(SUBSTRING_INDEX(codice, '-', -1) AS UNSIGNED))
             FROM issue WHERE id_progetto = %i",
            $projectId
        );
        return $prefix . str_pad((string)($last + 1), 4, '0', STR_PAD_LEFT);
    }

    private function addAutoNote(int $issueId, string $testo, array $user): void
    {
        $this->db->insert('issue_note', [
            'id_issue'   => $issueId,
            'nota'       => $testo,
            'tipo_nota'  => 'system',
            'utente_ins' => $user['usr_id'],
            'utente_upd' => $user['usr_id'],
        ]);
    }

    private function nullableInt(mixed $v): ?int
    {
        return ($v === null || $v === '' || $v === 'null' || $v === 0 || $v === '0') ? null : (int)$v;
    }

    private function nullableDate(mixed $v): ?string
    {
        return ($v === null || $v === '' || $v === '0000-00-00') ? null : (string)$v;
    }
}