<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\Pagination;
use MeekroDB;

class ClientService
{
    public function __construct(
        private readonly MeekroDB      $db,
        private readonly AccessService $accessService,
    ) {}

    // ---------------------------------------------------------------
    // Lista clienti accessibili all'utente con filtri opzionali
    // ---------------------------------------------------------------
    public function listForUser(array $user, array $filters = []): array
    {
        $ids = $this->accessService->getAccessibleIds(
            $user['usr_id'], $user['group'], $user['company_id'], 'client'
        );

        if (empty($ids)) {
            return Pagination::empty($filters);
        }

        $where  = 'WHERE id IN %li';
        $params = [$ids];

        if (!empty($filters['status'])) {
            $where   .= ' AND status = %s';
            $params[] = $filters['status'];
        }
        if (!empty($filters['q'])) {
            $where   .= ' AND (intestazione LIKE %ss OR piva LIKE %ss OR mail LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField("SELECT COUNT(*) FROM client $where", ...$params);

        $rows = $this->db->query(
            "SELECT id, intestazione, piva, cf, sede, telefono, mail, pec,
                    status, assegnatario, supervisor, utente_ins, tms_ins,
                    (SELECT u.name FROM user u WHERE u.usr_id = client.assegnatario) AS assegnatario_nome
             FROM client $where
             ORDER BY intestazione ASC
             $limitSql",
            ...[...$params, ...$limitParams]
        );

        return ['data' => $rows, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    // ---------------------------------------------------------------
    // Dettaglio cliente con persone di contatto, note, file
    // ---------------------------------------------------------------
    public function findById(int $id, int $companyId): ?array
    {
        $client = $this->db->queryFirstRow(
            'SELECT c.*, ua.name AS assegnatario_nome, us.name AS supervisor_nome
             FROM client c
             LEFT JOIN user ua ON ua.usr_id = c.assegnatario
             LEFT JOIN user us ON us.usr_id = c.supervisor
             WHERE c.id = %i AND c.company_id = %i',
            $id, $companyId
        );

        if (!$client) {
            return null;
        }

        $client['persons'] = $this->db->query(
            'SELECT * FROM client_person WHERE client_id = %i ORDER BY nominativo ASC',
            $id
        );

        $client['notes'] = $this->db->query(
            'SELECT n.*, u.name AS user_name, u.image_name
             FROM client_note n
             JOIN user u ON u.usr_id = n.utente_ins
             WHERE n.id_client = %i
             ORDER BY n.tms_ins DESC',
            $id
        );

        $client['files'] = $this->db->query(
            "SELECT * FROM files WHERE reference = 'client' AND id_reference = %i AND deleted = 0",
            $id
        );

        $client['projects'] = $this->db->query(
            'SELECT id, codice, nome, stato, data_apertura FROM project WHERE client_id = %i AND company_id = %i ORDER BY data_apertura DESC',
            $id, $companyId
        );

        $client['invoices'] = $this->db->query(
            "SELECT id, numero, data_emissione, status,
                    COALESCE((SELECT SUM(d.imponibile) FROM invoice_detail d WHERE d.invoice_id = invoice.id), 0) AS imponibile_totale
             FROM invoice
             WHERE client_id = %i AND company_id = %i
             ORDER BY data_emissione DESC",
            $id, $companyId
        );

        // Indicatori per la cancellazione
        $client['can_delete'] = $this->canDelete($id, $companyId);

        return $client;
    }

    // ---------------------------------------------------------------
    // Crea un nuovo cliente
    // ---------------------------------------------------------------
    public function create(array $data, array $user): ?array
    {
        $this->db->insert('client', [
            'intestazione' => trim($data['intestazione']),
            'piva'         => trim($data['piva'] ?? ''),
            'cf'           => $this->nullableStr($data['cf']          ?? null),
            'sede'         => trim($data['sede']),
            'telefono'     => $this->nullableStr($data['telefono']    ?? null),
            'mail'         => $this->nullableStr($data['mail']        ?? null),
            'pec'          => trim($data['pec'] ?? ''),
            'dettagli'     => $this->nullableStr($data['dettagli']    ?? null),
            'status'       => $data['status']    ?? 'attivo',
            'assegnatario' => $this->nullableStr($data['assegnatario'] ?? null),
            'supervisor'   => $this->nullableStr($data['supervisor']   ?? null),
            'company_id'   => $user['company_id'],
            'utente_ins'   => $user['usr_id'],
            'utente_upd'   => $user['usr_id'],
        ]);

        return $this->findById((int)$this->db->insertId(), $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Aggiorna i dati base del cliente
    // ---------------------------------------------------------------
    public function update(int $id, array $data, array $user): ?array
    {
        $fields = array_filter([
            'intestazione' => $data['intestazione'] ?? null,
            'piva'         => isset($data['piva'])         ? $this->nullableStr($data['piva'])         : null,
            'cf'           => isset($data['cf'])           ? $this->nullableStr($data['cf'])           : null,
            'sede'         => isset($data['sede'])         ? $this->nullableStr($data['sede'])         : null,
            'telefono'     => isset($data['telefono'])     ? $this->nullableStr($data['telefono'])     : null,
            'mail'         => isset($data['mail'])         ? $this->nullableStr($data['mail'])         : null,
            'pec'          => isset($data['pec'])          ? $this->nullableStr($data['pec'])          : null,
            'dettagli'     => isset($data['dettagli'])     ? $this->nullableStr($data['dettagli'])     : null,
            'assegnatario' => isset($data['assegnatario'])  ? $this->nullableStr($data['assegnatario']) : null,
            'supervisor'   => isset($data['supervisor'])    ? $this->nullableStr($data['supervisor'])   : null,
            'utente_upd'   => $user['usr_id'],
        ], fn($v) => $v !== null);

        if (!empty($fields)) {
            $this->db->update('client', $fields, 'id=%i', $id);
        }

        return $this->findById($id, $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Cambio stato
    // ---------------------------------------------------------------
    public function changeStatus(int $id, string $status, array $user): ?array
    {
        $this->db->update('client', [
            'status'     => $status,
            'utente_upd' => $user['usr_id'],
        ], 'id=%i', $id);

        return $this->findById($id, $user['company_id']);
    }

    // ---------------------------------------------------------------
    // Verifica se il cliente è eliminabile
    // ---------------------------------------------------------------
    public function canDelete(int $id, ?int $companyId = null): bool
    {
        // Le righe collegate vanno cercate solo nella company del cliente: le fatture SaaS
        // (company_id = 0) usano come client_id l'id della company cliente e non c'entrano.
        $companyId ??= (int) $this->db->queryFirstField('SELECT company_id FROM client WHERE id = %i', $id);
        $hasProjects   = (int) $this->db->queryFirstField('SELECT COUNT(1) FROM project WHERE client_id = %i AND company_id = %i', $id, $companyId);
        $hasInvoices   = (int) $this->db->queryFirstField('SELECT COUNT(1) FROM invoice WHERE client_id = %i AND company_id = %i', $id, $companyId);
        $hasQuotations = (int) $this->db->queryFirstField('SELECT COUNT(1) FROM quotation WHERE client_id = %i AND company_id = %i', $id, $companyId);

        return $hasProjects === 0 && $hasInvoices === 0 && $hasQuotations === 0;
    }

    // ---------------------------------------------------------------
    // Elimina il cliente e i dati associati
    // ---------------------------------------------------------------
    public function delete(int $id): void
    {
        $this->db->delete('client_note',   'id_client=%i', $id);
        $this->db->delete('client_person', 'client_id=%i', $id);
        $this->db->query(
            "UPDATE files SET deleted = 1 WHERE reference = 'client' AND id_reference = %i", $id
        );
        $this->db->delete('client', 'id=%i', $id);
    }

    // ---------------------------------------------------------------
    // Persone di contatto
    // ---------------------------------------------------------------
    public function addPerson(int $clientId, array $data, array $user): array
    {
        $this->db->insert('client_person', [
            'client_id'  => $clientId,
            'nominativo' => trim($data['nominativo']),
            'telefono'   => $this->nullableStr($data['telefono'] ?? null),
            'mail'       => $this->nullableStr($data['mail']     ?? null),
            'posizione'  => $this->nullableStr($data['posizione']?? null),
            'utente_ins' => $user['usr_id'],
            'utente_upd' => $user['usr_id'],
        ]);

        return $this->db->queryFirstRow(
            'SELECT * FROM client_person WHERE id = %i', $this->db->insertId()
        );
    }

    public function editPerson(int $clientId, int $personId, array $data, array $user): ?array
    {
        $person = $this->db->queryFirstRow('SELECT * FROM client_person WHERE id = %i AND client_id = %i', $personId, $clientId);
        if (!$person) {
            return null;
        }

        $this->db->update('client_person', [
            'nominativo' => trim($data['nominativo']      ?? $person['nominativo']),
            'telefono'   => $this->nullableStr($data['telefono']  ?? $person['telefono']),
            'mail'       => $this->nullableStr($data['mail']      ?? $person['mail']),
            'posizione'  => $this->nullableStr($data['posizione'] ?? $person['posizione']),
            'utente_upd' => $user['usr_id'],
        ], 'id=%i', $personId);

        return $this->db->queryFirstRow('SELECT * FROM client_person WHERE id = %i', $personId);
    }

    public function deletePerson(int $clientId, int $personId): void
    {
        $this->db->delete('client_person', 'id=%i AND client_id=%i', $personId, $clientId);
    }

    // ---------------------------------------------------------------
    // Note
    // ---------------------------------------------------------------
    public function addNote(int $clientId, array $data, array $user): array
    {
        $this->db->insert('client_note', [
            'id_client'  => $clientId,
            'nota'       => $data['nota'],
            'tipo_nota'  => 'note',
            'utente_ins' => $user['usr_id'],
            'utente_upd' => $user['usr_id'],
        ]);

        return $this->db->queryFirstRow(
            'SELECT n.*, u.name AS user_name, u.image_name
             FROM client_note n JOIN user u ON u.usr_id = n.utente_ins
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
        $author = $this->db->queryFirstField('SELECT utente_ins FROM client_note WHERE id = %i AND id_client = %i', $noteId, $parentId);
        if ($author !== null && $author !== $user['usr_id']) {
            return false;
        }
        $this->db->update('client_note', [
            'nota'       => $nota,
            'utente_upd' => $user['usr_id'],
        ], 'id=%i AND id_client=%i', $noteId, $parentId);
        return true;
    }

    /**
     * Elimina una nota solo se l'ha inserita l'utente stesso (anche gli Admin non cancellano le note altrui).
     * Ritorna false se la nota esiste ma è di un altro utente.
     */
    public function deleteNote(int $parentId, int $noteId, array $user): bool
    {
        $author = $this->db->queryFirstField('SELECT utente_ins FROM client_note WHERE id = %i AND id_client = %i', $noteId, $parentId);
        if ($author === null) {
            return true; // già assente: l'eliminazione è idempotente
        }
        if ($author !== $user['usr_id']) {
            return false;
        }
        $this->db->delete('client_note', 'id=%i AND id_client=%i', $noteId, $parentId);
        return true;
    }

    // ---------------------------------------------------------------
    // Validazione
    // ---------------------------------------------------------------
    public function validate(array $data, bool $isUpdate = false, ?int $companyId = null): array
    {
        $errors = [];

        // P.IVA e PEC del cliente servono alla fatturazione elettronica SDI: obbligatorie
        // solo se la company che lo crea fattura in italiano (profilo 'it').
        $lingua = $companyId
            ? ($this->db->queryFirstField('SELECT lingua FROM company WHERE id = %i', $companyId) ?: 'it')
            : 'it';

        if (!$isUpdate && empty($data['intestazione'])) {
            $errors[] = 'Il nome/intestazione è obbligatorio';
        }

        if (!$isUpdate && $lingua === 'it' && empty($data['piva'])) {
            $errors[] = 'La P.IVA è obbligatoria';
        }

        if (!$isUpdate && $lingua === 'it' && empty($data['pec'])) {
            $errors[] = 'La PEC è obbligatoria';
        }

        if (!$isUpdate && empty($data['sede'])) {
            $errors[] = 'La sede è obbligatoria';
        }

        if (!$isUpdate && empty($data['assegnatario'])) {
            $errors[] = "L'assegnatario è obbligatorio";
        }

        if (!$isUpdate && empty($data['supervisor'])) {
            $errors[] = 'Il supervisore è obbligatorio';
        }

        if (!empty($data['mail']) && !filter_var($data['mail'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email non valida';
        }

        if (!empty($data['pec']) && !filter_var($data['pec'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'PEC non valida';
        }

        return $errors;
    }

    // ---------------------------------------------------------------
    // Helpers privati
    // ---------------------------------------------------------------
    private function nullableStr(mixed $v): ?string
    {
        if ($v === null || $v === '' || $v === 'undefined') {
            return null;
        }
        return (string) $v;
    }
}