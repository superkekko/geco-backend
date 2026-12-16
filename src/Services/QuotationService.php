<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\Pagination;
use MeekroDB;

class QuotationService
{
    // Stati di default per la pipeline commerciale (allineati al vecchio config di sistema)
    private const STATUS_LIST = ['Aperta', 'In negoziazione', 'Vinta', 'Persa'];
    private const STATUS_WON  = 'Vinta';
    private const STATUS_LOST = 'Persa';

    public function __construct(
        private readonly MeekroDB      $db,
        private readonly AccessService $accessService,
    ) {}

    // ---------------------------------------------------------------
    // Lista preventivi visibili all'utente
    // ---------------------------------------------------------------
    public function listForUser(array $user, array $filters = []): array
    {
        $ids = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'quotation'
        );

        if (empty($ids)) {
            return Pagination::empty($filters);
        }

        $where  = 'WHERE o.id IN %li';
        $params = [$ids];

        if (!empty($filters['stato'])) {
            $where   .= ' AND o.stato = %s';
            $params[] = $filters['stato'];
        } elseif (!empty($filters['exclude_closed'])) {
            // Nasconde di default i preventivi ormai chiusi (vinti/persi);
            // ignorato se e' stato scelto uno stato specifico (sopra).
            $where   .= ' AND o.stato NOT IN %ls';
            $params[] = ['Vinta', 'Persa'];
        }
        if (!empty($filters['client_id'])) {
            $where   .= ' AND o.client_id = %i';
            $params[] = (int) $filters['client_id'];
        }
        if (!empty($filters['q'])) {
            $where   .= ' AND (o.codice LIKE %ss OR c.intestazione LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM quotation o JOIN client c ON o.client_id = c.id $where",
            ...$params
        );

        $rows = $this->db->query(
            "SELECT o.*, c.intestazione, c.assegnatario AS client_assegnatario,
                    (SELECT u.name FROM user u WHERE u.usr_id = o.assegnatario) AS assegnatario_nome
             FROM quotation o
             JOIN client c ON o.client_id = c.id
             $where
             ORDER BY o.tms_ins DESC
             $limitSql",
            ...[...$params, ...$limitParams]
        );

        return ['data' => $rows, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    // ---------------------------------------------------------------
    // Dettaglio preventivo con attività e note
    // ---------------------------------------------------------------
    public function findById(int $id, int $companyId): ?array
    {
        $quotation = $this->db->queryFirstRow(
            "SELECT o.*, c.intestazione, c.assegnatario AS client_assegnatario,
                    ua.name AS assegnatario_nome
             FROM quotation o
             JOIN client c ON o.client_id = c.id
             LEFT JOIN user ua ON ua.usr_id = o.assegnatario
             WHERE o.id = %i AND o.company_id = %i",
            $id, $companyId
        );

        if (!$quotation) {
            return null;
        }

        $quotation['activities'] = $this->db->query(
            'SELECT a.*, CASE WHEN a.data_scadenza < NOW() THEN 1 ELSE 0 END AS scaduta
             FROM quotation_activity a
             WHERE a.id_quotation = %i
             ORDER BY a.completata ASC, a.data_scadenza ASC',
            $id
        );

        $quotation['notes'] = $this->db->query(
            'SELECT n.*, u.name AS user_name, u.image_name
             FROM quotation_note n
             JOIN user u ON u.usr_id = n.utente_ins
             WHERE n.id_quotation = %i
             ORDER BY n.tms_ins DESC',
            $id
        );

        $quotation['files'] = $this->db->query(
            "SELECT * FROM files WHERE reference = 'quotation' AND id_reference = %i AND deleted = 0",
            $id
        );

        return $quotation;
    }

    // ---------------------------------------------------------------
    // Crea un nuovo preventivo con numerazione automatica per anno/company
    // ---------------------------------------------------------------
    public function create(array $data, array $user): ?array
    {
        $codice = $this->generateCode($user['company_id']);

        $this->db->insert('quotation', [
            'codice'        => $codice,
            'nome'          => trim($data['nome']),
            'client_id'     => (int) $data['client_id'],
            'assegnatario'  => $this->nullableStr($data['assegnatario'] ?? null),
            'dettagli'      => $this->nullableStr($data['dettagli'] ?? null),
            'stato'         => $data['stato'] ?? self::STATUS_LIST[0],
            'importo'       => $this->nullableFloat($data['importo'] ?? null),
            'affidabilita'  => $this->nullableFloat($data['affidabilita'] ?? null),
            'data_chiusura' => $this->nullableStr($data['data_chiusura'] ?? null),
            'company_id'    => $user['company_id'],
            'utente_ins'    => $user['usr_id'],
            'utente_upd'    => $user['usr_id'],
        ]);

        return $this->findById((int) $this->db->insertId(), $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Aggiorna i dati base del preventivo
    // ---------------------------------------------------------------
    public function update(int $id, array $data, array $user): ?array
    {
        $fields = array_filter([
            'nome'          => $data['nome']         ?? null,
            'client_id'     => isset($data['client_id']) ? (int) $data['client_id'] : null,
            'assegnatario'  => isset($data['assegnatario']) ? $this->nullableStr($data['assegnatario']) : null,
            'dettagli'      => isset($data['dettagli']) ? $this->nullableStr($data['dettagli']) : null,
            'importo'       => isset($data['importo']) ? $this->nullableFloat($data['importo']) : null,
            'affidabilita'  => isset($data['affidabilita']) ? $this->nullableFloat($data['affidabilita']) : null,
            'data_chiusura' => isset($data['data_chiusura']) ? $this->nullableStr($data['data_chiusura']) : null,
            'utente_upd'    => $user['usr_id'],
        ], fn($v) => $v !== null);

        if (!empty($fields)) {
            $this->db->update('quotation', $fields, 'id=%i', $id);
        }

        return $this->findById($id, $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Cambio stato — allinea automaticamente l'affidabilità su vinta/persa
    // ---------------------------------------------------------------
    public function changeStatus(int $id, string $stato, array $user): ?array
    {
        $fields = [
            'stato'      => $stato,
            'utente_upd' => $user['usr_id'],
        ];

        if ($stato === self::STATUS_WON) {
            $fields['affidabilita'] = 100;
            $fields['data_chiusura'] = date('Y-m-d');
        } elseif ($stato === self::STATUS_LOST) {
            $fields['affidabilita'] = 0;
            $fields['data_chiusura'] = date('Y-m-d');
        }

        $this->db->update('quotation', $fields, 'id=%i', $id);

        return $this->findById($id, $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Elimina il preventivo
    // ---------------------------------------------------------------
    public function delete(int $id): void
    {
        $this->db->delete('quotation_note',     'id_quotation=%i', $id);
        $this->db->delete('quotation_activity', 'id_quotation=%i', $id);
        $this->db->query(
            "UPDATE files SET deleted = 1 WHERE reference = 'quotation' AND id_reference = %i", $id
        );
        $this->db->delete('quotation', 'id=%i', $id);
    }

    // ---------------------------------------------------------------
    // Attività
    // ---------------------------------------------------------------
    public function addActivity(int $quotationId, array $data, array $user): array
    {
        $this->db->insert('quotation_activity', [
            'id_quotation'  => $quotationId,
            'descrizione'   => $data['descrizione'],
            'data_scadenza' => $this->nullableStr($data['data_scadenza'] ?? null),
            'completata'    => (int) ($data['completata'] ?? 0),
            'utente_ins'    => $user['usr_id'],
            'utente_upd'    => $user['usr_id'],
        ]);

        return $this->db->queryFirstRow('SELECT * FROM quotation_activity WHERE id = %i', $this->db->insertId());
    }

    public function editActivity(int $quotationId, int $activityId, array $data, array $user): ?array
    {
        $activity = $this->db->queryFirstRow('SELECT * FROM quotation_activity WHERE id = %i AND id_quotation = %i', $activityId, $quotationId);
        if (!$activity) {
            return null;
        }

        $this->db->update('quotation_activity', [
            'descrizione'   => $data['descrizione']   ?? $activity['descrizione'],
            'data_scadenza' => array_key_exists('data_scadenza', $data) ? $this->nullableStr($data['data_scadenza']) : $activity['data_scadenza'],
            'completata'    => isset($data['completata']) ? (int) $data['completata'] : $activity['completata'],
            'utente_upd'    => $user['usr_id'],
        ], 'id=%i', $activityId);

        return $this->db->queryFirstRow('SELECT * FROM quotation_activity WHERE id = %i', $activityId);
    }

    public function deleteActivity(int $quotationId, int $activityId): void
    {
        $this->db->delete('quotation_activity', 'id=%i AND id_quotation=%i', $activityId, $quotationId);
    }

    // ---------------------------------------------------------------
    // Note
    // ---------------------------------------------------------------
    public function addNote(int $quotationId, array $data, array $user): array
    {
        $this->db->insert('quotation_note', [
            'id_quotation' => $quotationId,
            'nota'         => $data['nota'],
            'tipo_nota'    => 'note',
            'utente_ins'   => $user['usr_id'],
            'utente_upd'   => $user['usr_id'],
        ]);

        return $this->db->queryFirstRow(
            'SELECT n.*, u.name AS user_name, u.image_name
             FROM quotation_note n JOIN user u ON u.usr_id = n.utente_ins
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
        $author = $this->db->queryFirstField('SELECT utente_ins FROM quotation_note WHERE id = %i AND id_quotation = %i', $noteId, $parentId);
        if ($author !== null && $author !== $user['usr_id']) {
            return false;
        }
        $this->db->update('quotation_note', [
            'nota'       => $nota,
            'utente_upd' => $user['usr_id'],
        ], 'id=%i AND id_quotation=%i', $noteId, $parentId);
        return true;
    }

    /**
     * Elimina una nota solo se l'ha inserita l'utente stesso (anche gli Admin non cancellano le note altrui).
     * Ritorna false se la nota esiste ma è di un altro utente.
     */
    public function deleteNote(int $parentId, int $noteId, array $user): bool
    {
        $author = $this->db->queryFirstField('SELECT utente_ins FROM quotation_note WHERE id = %i AND id_quotation = %i', $noteId, $parentId);
        if ($author === null) {
            return true; // già assente: l'eliminazione è idempotente
        }
        if ($author !== $user['usr_id']) {
            return false;
        }
        $this->db->delete('quotation_note', 'id=%i AND id_quotation=%i', $noteId, $parentId);
        return true;
    }

    // ---------------------------------------------------------------
    // Validazione
    // ---------------------------------------------------------------
    public function validate(array $data, bool $isUpdate = false): array
    {
        $errors = [];

        if (!$isUpdate) {
            if (empty($data['nome'])) {
                $errors[] = 'Il nome del preventivo è obbligatorio';
            }
            if (empty($data['client_id'])) {
                $errors[] = 'Il cliente è obbligatorio';
            }
        }

        if (isset($data['importo']) && $data['importo'] !== '' && !is_numeric(str_replace(',', '.', (string) $data['importo']))) {
            $errors[] = 'L\'importo deve essere un numero';
        }

        return $errors;
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------
    private function generateCode(int $companyId): string
    {
        $year = date('Y');
        $last = (int) $this->db->queryFirstField(
            'SELECT MAX(CAST(SUBSTR(codice, 6, 4) AS UNSIGNED)) FROM quotation WHERE SUBSTR(codice, 1, 4) = %s AND company_id = %i',
            $year, $companyId
        );
        return $year . '-' . str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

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