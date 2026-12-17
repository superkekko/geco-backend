<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\Pagination;
use MeekroDB;

class EmployeeService
{
    // Stati di default per l'employee (allineati al vecchio config di sistema)
    private const STATUS_LIST   = ['In prova', 'Attivo', 'Cessato'];
    private const STATUS_ACTIVE = 'Attivo';
    private const STATUS_ENDED  = 'Cessato';

    public function __construct(
        private readonly MeekroDB      $db,
        private readonly AccessService $accessService,
    ) {}

    // ---------------------------------------------------------------
    // Lista dipendenti visibili all'utente
    // ---------------------------------------------------------------
    public function listForUser(array $user, array $filters = []): array
    {
        $ids = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'employee'
        );

        if (empty($ids)) {
            return Pagination::empty($filters);
        }

        $where  = 'WHERE e.id IN %li';
        $params = [$ids];

        if (!empty($filters['status'])) {
            $where   .= ' AND e.status = %s';
            $params[] = $filters['status'];
        } elseif (!empty($filters['exclude_closed'])) {
            // Nasconde di default i dipendenti cessati; ignorato se e' stato
            // scelto uno stato specifico.
            $where   .= ' AND e.status NOT IN %ls';
            $params[] = ['Cessato'];
        }

        if (!empty($filters['q'])) {
            $where   .= ' AND (e.nominativo LIKE %ss OR u.name LIKE %ss OR u.email LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM employee e LEFT JOIN user u ON u.usr_id = e.usr_id $where",
            ...$params
        );

        $rows = $this->db->query(
            "SELECT e.*, u.gruppo, u.name AS user_name
             FROM employee e
             LEFT JOIN user u ON u.usr_id = e.usr_id
             $where
             ORDER BY e.nominativo ASC
             $limitSql",
            ...[...$params, ...$limitParams]
        );

        return ['data' => $rows, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    // ---------------------------------------------------------------
    // Dettaglio dipendente: dati anagrafici, account utente collegato,
    // studi/certificazioni/competenze, note, file.
    // ---------------------------------------------------------------
    public function findById(int $id, int $companyId): ?array
    {
        $employee = $this->db->queryFirstRow(
            "SELECT e.*, u.id AS user_id, u.name, u.email AS work_email, u.image_name,
                    u.gruppo, u.scheduler, u.sede, u.costo, u.ore_lav,
                    u.ferie_annuali, u.permessi_annuali, u.valid AS user_valid
             FROM employee e
             LEFT JOIN user u ON u.usr_id = e.usr_id
             WHERE e.id = %i AND e.company_id = %i",
            $id, $companyId
        );

        if (!$employee) {
            return null;
        }

        $employee['studi'] = $this->db->query(
            "SELECT * FROM user_skill WHERE user_id = %i AND tipologia = 'studi' ORDER BY data_inizio DESC",
            $id
        );
        $employee['certificazioni'] = $this->db->query(
            "SELECT * FROM user_skill WHERE user_id = %i AND tipologia = 'cert' ORDER BY data_inizio DESC, data_scadenza",
            $id
        );
        $employee['competenze'] = $this->db->query(
            "SELECT * FROM user_skill WHERE user_id = %i AND tipologia = 'skill'",
            $id
        );

        $employee['notes'] = $this->db->query(
            'SELECT n.*, u.name AS user_name, u.image_name
             FROM employee_note n
             JOIN user u ON u.usr_id = n.utente_ins
             WHERE n.id_employee = %i
             ORDER BY n.tms_ins DESC',
            $id
        );

        $employee['files'] = $this->db->query(
            "SELECT * FROM files WHERE reference = 'employee' AND id_reference = %i AND deleted = 0",
            $id
        );

        // Eliminabile solo se non collegato a un account utente attivo
        $employee['can_delete'] = empty($employee['usr_id']) && $employee['status'] !== self::STATUS_ACTIVE;

        return $employee;
    }

    // ---------------------------------------------------------------
    // Crea un nuovo dipendente
    // ---------------------------------------------------------------
    public function create(array $data, array $user): ?array
    {
        $this->db->insert('employee', [
            'nominativo'  => trim($data['nominativo']),
            'cf'          => $this->nullableStr($data['cf'] ?? null),
            'piva'        => $this->nullableStr($data['piva'] ?? null),
            'indirizzo'   => $this->nullableStr($data['indirizzo'] ?? null),
            'telefono'    => $this->nullableStr($data['telefono'] ?? null),
            'mail'        => $this->nullableStr($data['mail'] ?? null),
            'usr_id'      => $this->nullableStr($data['usr_id'] ?? null),
            'dettagli'    => $this->nullableStr($data['dettagli'] ?? null),
            'status'      => $data['status'] ?? self::STATUS_LIST[0],
            'data_inizio' => $this->nullableStr($data['data_inizio'] ?? null),
            'data_fine'   => $this->nullableStr($data['data_fine'] ?? null),
            'ral'         => $this->nullableFloat($data['ral'] ?? null),
            'company_id'  => $user['company_id'],
            'utente_ins'  => $user['usr_id'],
            'utente_upd'  => $user['usr_id'],
        ]);

        return $this->findById((int) $this->db->insertId(), $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Aggiorna i dati anagrafici del dipendente
    // ---------------------------------------------------------------
    public function update(int $id, array $data, array $user): ?array
    {
        $fields = array_filter([
            'nominativo'  => $data['nominativo'] ?? null,
            'cf'          => isset($data['cf'])        ? $this->nullableStr($data['cf'])        : null,
            'piva'        => isset($data['piva'])      ? $this->nullableStr($data['piva'])      : null,
            'indirizzo'   => isset($data['indirizzo']) ? $this->nullableStr($data['indirizzo']) : null,
            'telefono'    => isset($data['telefono'])  ? $this->nullableStr($data['telefono'])  : null,
            'mail'        => isset($data['mail'])      ? $this->nullableStr($data['mail'])      : null,
            'usr_id'      => isset($data['usr_id'])    ? $this->nullableStr($data['usr_id'])    : null,
            'dettagli'    => isset($data['dettagli'])  ? $this->nullableStr($data['dettagli'])  : null,
            'data_inizio' => isset($data['data_inizio']) ? $this->nullableStr($data['data_inizio']) : null,
            'data_fine'   => isset($data['data_fine'])   ? $this->nullableStr($data['data_fine'])   : null,
            'ral'         => isset($data['ral'])       ? $this->nullableFloat($data['ral'])     : null,
            'utente_upd'  => $user['usr_id'],
        ], fn($v) => $v !== null);

        // Scollegare l'utente: usr_id inviato vuoto (il filtro sopra scarta i null)
        if (array_key_exists('usr_id', $data) && $this->nullableStr($data['usr_id']) === null) {
            $fields['usr_id'] = null;
        }

        if (!empty($fields)) {
            $this->db->update('employee', $fields, 'id=%i AND company_id=%i', $id, (int) $user['company_id']);
        }

        return $this->findById($id, $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Aggiorna i dati dell'account utente collegato al dipendente
    // (sede, scheduler, costo, ore lavorative, gruppo/ruolo)
    // ---------------------------------------------------------------
    public function updateLinkedUser(int $employeeId, int $userId, array $data, array $user): array
    {
        // L'utente deve essere proprio quello collegato a questo dipendente, della
        // stessa company (altrimenti un ruolo HR potrebbe modificare utenti altrui).
        $existing = $this->db->queryFirstRow(
            'SELECT u.* FROM user u
             JOIN employee e ON e.usr_id = u.usr_id AND e.company_id = u.company_id
             WHERE u.id = %i AND e.id = %i AND u.company_id = %i',
            $userId, $employeeId, (int) $user['company_id']
        );
        if (!$existing || (str_contains((string) $existing['gruppo'], 'SuperAdmin') && !$this->hasGroup($user, 'SuperAdmin'))) {
            return ['success' => false, 'message' => 'Utente collegato non trovato', 'data' => null];
        }

        $fields = array_filter([
            'sede'             => $data['sede']      ?? null,
            'scheduler'        => isset($data['scheduler']) ? $this->nullableStr($data['scheduler']) : null,
            'costo'            => isset($data['costo'])     ? $this->nullableFloat($data['costo'])   : null,
            'ore_lav'          => isset($data['ore_lav']) ? $this->nullableFloat($data['ore_lav']) : null,
            'ferie_annuali'    => isset($data['ferie_annuali']) ? $this->nullableFloat($data['ferie_annuali']) : null,
            'permessi_annuali' => isset($data['permessi_annuali']) ? $this->nullableFloat($data['permessi_annuali']) : null,
        ], fn($v) => $v !== null);

        if (!empty($data['gruppo'])) {
            $groups = is_array($data['gruppo']) ? $data['gruppo'] : explode(',', (string) $data['gruppo']);
            $groups = array_values(array_filter(array_map('trim', array_map('strval', $groups))));
            // Ruoli noti; solo SuperAdmin assegna SuperAdmin, e solo Admin/SuperAdmin assegnano Admin
            // (altrimenti un ruolo HR potrebbe promuovere sé stesso o altri ad amministratore).
            foreach ($groups as $g) {
                $forbidden = !in_array($g, UserService::VALID_GROUPS, true)
                    || ($g === 'SuperAdmin' && !$this->hasGroup($user, 'SuperAdmin'))
                    || ($g === 'Admin' && !$this->hasGroup($user, 'SuperAdmin') && !$this->hasGroup($user, 'Admin'));
                if ($forbidden) {
                    return ['success' => false, 'message' => "Ruolo non assegnabile: '{$g}'", 'data' => null];
                }
            }
            $fields['gruppo'] = implode(',', $groups);
        }

        if (!empty($fields)) {
            $this->db->update('user', $fields, 'id=%i', $userId);
        }

        return ['success' => true, 'message' => 'Utente collegato aggiornato', 'data' => null];
    }

    // ---------------------------------------------------------------
    // Cambio stato — allinea la validità dell'account utente collegato
    // ---------------------------------------------------------------
    private function hasGroup(array $user, string $group): bool
    {
        $groups = array_map('trim', explode(',', (string) ($user['group'] ?? '')));
        return in_array($group, $groups, true);
    }

    public function changeStatus(int $id, string $status, array $user): ?array
    {
        $this->db->update('employee', [
            'status'     => $status,
            'utente_upd' => $user['usr_id'],
        ], 'id=%i', $id);

        $userId = $this->db->queryFirstField(
            'SELECT u.id FROM employee e LEFT JOIN user u ON u.usr_id = e.usr_id AND u.company_id = e.company_id WHERE e.id = %i AND e.company_id = %i', $id, (int) $user['company_id']
        );

        if (!empty($userId)) {
            if ($status === self::STATUS_ENDED) {
                $this->db->update('user', ['valid' => 0], 'id=%i', $userId);
            } elseif ($status === self::STATUS_ACTIVE) {
                $this->db->update('user', ['valid' => 1], 'id=%i', $userId);
            }
        }

        return $this->findById($id, $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Elimina il dipendente
    // ---------------------------------------------------------------
    public function delete(int $id): void
    {
        $this->db->delete('employee_note', 'id_employee=%i', $id);
        $this->db->query(
            "UPDATE files SET deleted = 1 WHERE reference = 'employee' AND id_reference = %i", $id
        );
        $this->db->delete('employee', 'id=%i', $id);
    }

    // ---------------------------------------------------------------
    // Note
    // ---------------------------------------------------------------
    public function addNote(int $employeeId, array $data, array $user): array
    {
        $this->db->insert('employee_note', [
            'id_employee' => $employeeId,
            'nota'        => $data['nota'],
            'tipo_nota'   => 'note',
            'utente_ins'  => $user['usr_id'],
            'utente_upd'  => $user['usr_id'],
        ]);

        return $this->db->queryFirstRow(
            'SELECT n.*, u.name AS user_name, u.image_name
             FROM employee_note n JOIN user u ON u.usr_id = n.utente_ins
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
        $author = $this->db->queryFirstField('SELECT utente_ins FROM employee_note WHERE id = %i AND id_employee = %i', $noteId, $parentId);
        if ($author !== null && $author !== $user['usr_id']) {
            return false;
        }
        $this->db->update('employee_note', [
            'nota'       => $nota,
            'utente_upd' => $user['usr_id'],
        ], 'id=%i AND id_employee=%i', $noteId, $parentId);
        return true;
    }

    /**
     * Elimina una nota solo se l'ha inserita l'utente stesso (anche gli Admin non cancellano le note altrui).
     * Ritorna false se la nota esiste ma è di un altro utente.
     */
    public function deleteNote(int $parentId, int $noteId, array $user): bool
    {
        $author = $this->db->queryFirstField('SELECT utente_ins FROM employee_note WHERE id = %i AND id_employee = %i', $noteId, $parentId);
        if ($author === null) {
            return true; // già assente: l'eliminazione è idempotente
        }
        if ($author !== $user['usr_id']) {
            return false;
        }
        $this->db->delete('employee_note', 'id=%i AND id_employee=%i', $noteId, $parentId);
        return true;
    }

    // ---------------------------------------------------------------
    // Validazione
    // ---------------------------------------------------------------
    /**
     * Collegamento utente-dipendente 1 a 1: lo stesso utente non può essere
     * collegato a più di un dipendente (il dipendente ha un solo utente per costruzione).
     */
    public function isUserLinkedElsewhere(?string $usrId, int $companyId, ?int $exceptEmployeeId = null): bool
    {
        if ($usrId === null || $usrId === '') {
            return false;
        }
        return (bool) $this->db->queryFirstField(
            'SELECT id FROM employee WHERE usr_id = %s AND company_id = %i AND id <> %i LIMIT 1',
            $usrId, $companyId, $exceptEmployeeId ?? 0
        );
    }

    public function validate(array $data, bool $isUpdate = false): array
    {
        $errors = [];

        if (!$isUpdate && empty($data['nominativo'])) {
            $errors[] = 'Il nominativo è obbligatorio';
        }

        if (!empty($data['mail']) && !filter_var($data['mail'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email non valida';
        }

        return $errors;
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------
    private function nullableStr(mixed $v): ?string
    {
        if ($v === null || $v === '' || $v === 'undefined') {
            return null;
        }
        return (string) $v;
    }

    private function nullableFloat(mixed $v): ?float
    {
        if ($v === null || $v === '' || $v === 'undefined') {
            return null;
        }
        return (float) str_replace(',', '.', (string) $v);
    }
}