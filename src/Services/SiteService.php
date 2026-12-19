<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;

/**
 * Sedi della company con festività dedicate inserite a mano (patrono, chiusure aziendali,
 * festività regionali). Ogni sede ha un paese (ISO a 2 lettere, per le festività nazionali)
 * e un elenco di date; quelle "ricorrenti" valgono ogni anno (stesso mese/giorno).
 * Gli utenti si collegano a una sede con `user.site_id`.
 */
class SiteService
{
    public function __construct(private readonly MeekroDB $db) {}

    /** @return array<int, array<string, mixed>> */
    public function list(int $companyId): array
    {
        $sites = $this->db->query(
            'SELECT s.id, s.nome, s.paese,
                    (SELECT COUNT(*) FROM user u WHERE u.site_id = s.id AND u.company_id = s.company_id) AS utenti
             FROM company_site s WHERE s.company_id = %i ORDER BY s.nome',
            $companyId
        );
        foreach ($sites as &$s) {
            $s['id']     = (int) $s['id'];
            $s['utenti'] = (int) $s['utenti'];
            $s['holidays'] = $this->holidays($s['id']);
        }
        return $sites;
    }

    public function find(int $id, int $companyId): ?array
    {
        $s = $this->db->queryFirstRow(
            'SELECT s.id, s.nome, s.paese,
                    (SELECT COUNT(*) FROM user u WHERE u.site_id = s.id AND u.company_id = s.company_id) AS utenti
             FROM company_site s WHERE s.id = %i AND s.company_id = %i',
            $id, $companyId
        );
        if (!$s) {
            return null;
        }
        $s['id']       = (int) $s['id'];
        $s['utenti']   = (int) $s['utenti'];
        $s['holidays'] = $this->holidays($s['id']);
        return $s;
    }

    /** @return array{errors: string[], data: ?array} */
    public function save(?int $id, int $companyId, array $data): array
    {
        $errors = [];
        $nome   = trim((string) ($data['nome'] ?? ''));
        $paese  = strtoupper(trim((string) ($data['paese'] ?? 'IT')));
        if ($nome === '') {
            $errors[] = 'Il nome della sede è obbligatorio';
        } elseif (mb_strlen($nome) > 100) {
            $errors[] = 'Il nome della sede non può superare 100 caratteri';
        }
        if (!preg_match('/^[A-Z]{2}$/', $paese)) {
            $errors[] = 'Il paese deve essere un codice di 2 lettere (es. IT)';
        }

        $holidays = [];
        $seen     = [];
        foreach ((array) ($data['holidays'] ?? []) as $h) {
            $date = (string) ($h['data'] ?? '');
            $d    = \DateTime::createFromFormat('Y-m-d', $date);
            if (!$d || $d->format('Y-m-d') !== $date) {
                $errors[] = 'Data festività non valida';
                continue;
            }
            $desc = trim((string) ($h['descrizione'] ?? ''));
            if (mb_strlen($desc) > 150) {
                $errors[] = 'La descrizione della festività non può superare 150 caratteri';
                continue;
            }
            if (isset($seen[$date])) {
                $errors[] = 'Festività duplicate nella stessa data';
                continue;
            }
            $seen[$date] = true;
            $holidays[]  = ['data' => $date, 'descrizione' => $desc, 'ricorrente' => !empty($h['ricorrente']) ? 1 : 0];
        }

        if (!$errors) {
            $dup = $this->db->queryFirstField(
                'SELECT COUNT(*) FROM company_site WHERE company_id = %i AND nome = %s AND id <> %i',
                $companyId, $nome, $id ?? 0
            );
            if ((int) $dup > 0) {
                $errors[] = 'Esiste già una sede con questo nome';
            }
        }
        if (!$errors && $id !== null && !$this->find($id, $companyId)) {
            return ['errors' => ['Sede non trovata'], 'data' => null];
        }
        if ($errors) {
            return ['errors' => array_values(array_unique($errors)), 'data' => null];
        }

        $this->db->startTransaction();
        try {
            if ($id === null) {
                $this->db->insert('company_site', ['company_id' => $companyId, 'nome' => $nome, 'paese' => $paese]);
                $id = (int) $this->db->insertId();
            } else {
                $this->db->update('company_site', ['nome' => $nome, 'paese' => $paese], 'id=%i AND company_id=%i', $id, $companyId);
                // Gli utenti della sede mantengono il testo "sede" allineato (nome + paese)
                $this->db->update('user', ['sede' => "$nome ($paese)"], 'site_id=%i AND company_id=%i', $id, $companyId);
            }
            $this->db->delete('company_site_holiday', 'site_id=%i', $id);
            foreach ($holidays as $h) {
                $this->db->insert('company_site_holiday', ['site_id' => $id] + $h);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return ['errors' => [], 'data' => $this->find($id, $companyId)];
    }

    public function delete(int $id, int $companyId): bool
    {
        if (!$this->find($id, $companyId)) {
            return false;
        }
        $this->db->startTransaction();
        try {
            // Gli utenti restano collegati al solo paese (campo "sede" invariato)
            $this->db->update('user', ['site_id' => null], 'site_id=%i AND company_id=%i', $id, $companyId);
            $this->db->delete('company_site_holiday', 'site_id=%i', $id);
            $this->db->delete('company_site', 'id=%i AND company_id=%i', $id, $companyId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return true;
    }

    /** Sede valida e della company: restituisce nome e paese, altrimenti null. */
    public function resolve(int $siteId, int $companyId): ?array
    {
        return $this->db->queryFirstRow('SELECT id, nome, paese FROM company_site WHERE id = %i AND company_id = %i', $siteId, $companyId) ?: null;
    }

    private function holidays(int $siteId): array
    {
        return array_map(
            fn($h) => ['data' => (string) $h['data'], 'descrizione' => (string) $h['descrizione'], 'ricorrente' => (int) $h['ricorrente'] === 1],
            $this->db->query('SELECT data, descrizione, ricorrente FROM company_site_holiday WHERE site_id = %i ORDER BY data', $siteId)
        );
    }
}
