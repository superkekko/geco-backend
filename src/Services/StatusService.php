<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\I18n;
use MeekroDB;

/**
 * Stati personalizzabili per company di task e issue.
 *
 * Ogni company ha il proprio elenco ordinato di stati per entità ('task', 'issue'),
 * con esattamente uno stato "finale" (chiude l'elemento: data completamento, task al 100%,
 * nascosto dai filtri "nascondi chiusi" e conteggiato come chiuso nelle dashboard).
 * Se per una company non è presente nessuna riga si usano i default. I nomi dei default
 * restano in italiano perché il frontend li traduce; i nomi personalizzati sono mostrati così come inseriti.
 */
class StatusService
{
    public const ENTITIES = ['task', 'issue'];

    /** @var array<string, array<int, array{nome:string, finale:bool}>> */
    public const DEFAULTS = [
        'task'  => [['nome' => 'Da fare', 'finale' => false], ['nome' => 'In corso', 'finale' => false], ['nome' => 'Completato', 'finale' => true]],
        'issue' => [['nome' => 'Aperta', 'finale' => false], ['nome' => 'In corso', 'finale' => false], ['nome' => 'Chiusa', 'finale' => true]],
    ];

    public function __construct(private readonly MeekroDB $db) {}

    /** @return array<int, array{id:?int, nome:string, finale:bool}> */
    public function list(int $companyId, string $entity): array
    {
        $rows = $this->db->query(
            'SELECT id, nome, finale FROM company_status WHERE company_id = %i AND entity = %s ORDER BY posizione, id',
            $companyId, $entity
        );
        if (!$rows) {
            return array_map(fn($d) => ['id' => null, 'nome' => $d['nome'], 'finale' => $d['finale']], self::DEFAULTS[$entity] ?? []);
        }
        return array_map(fn($r) => ['id' => (int) $r['id'], 'nome' => (string) $r['nome'], 'finale' => (int) $r['finale'] === 1], $rows);
    }

    /** @return string[] */
    public function names(int $companyId, string $entity): array
    {
        return array_column($this->list($companyId, $entity), 'nome');
    }

    public function final(int $companyId, string $entity): string
    {
        foreach ($this->list($companyId, $entity) as $s) {
            if ($s['finale']) {
                return $s['nome'];
            }
        }
        $names = $this->names($companyId, $entity);
        return end($names) ?: '';
    }

    /** Stato assegnato di default ai nuovi elementi: il primo dell'elenco. */
    public function initial(int $companyId, string $entity): string
    {
        return $this->names($companyId, $entity)[0] ?? '';
    }

    public function isValid(int $companyId, string $entity, string $nome): bool
    {
        return in_array($nome, $this->names($companyId, $entity), true);
    }

    /** Crea gli stati di default per una company nuova. */
    public function seed(int $companyId): void
    {
        foreach (self::DEFAULTS as $entity => $items) {
            foreach ($items as $pos => $d) {
                $this->db->insertIgnore('company_status', [
                    'company_id' => $companyId, 'entity' => $entity,
                    'nome' => $d['nome'], 'posizione' => $pos + 1, 'finale' => $d['finale'] ? 1 : 0,
                ]);
            }
        }
    }

    /**
     * Sostituisce l'elenco degli stati. $items = [['id' => ?int, 'nome' => string, 'finale' => bool], ...] nell'ordine voluto.
     * Una voce con id e nome diverso rinomina lo stato anche sugli elementi esistenti; una voce rimossa
     * è ammessa solo se nessun elemento la usa.
     *
     * @return array{errors: string[], data: array}
     */
    public function save(int $companyId, string $entity, array $items): array
    {
        $errors = [];
        $clean  = [];
        $seen   = [];
        $finals = 0;
        foreach ($items as $it) {
            $nome = trim((string) ($it['nome'] ?? ''));
            if ($nome === '') {
                $errors[] = 'Il nome dello stato è obbligatorio';
                continue;
            }
            if (mb_strlen($nome) > 60) {
                $errors[] = 'Il nome dello stato non può superare 60 caratteri';
                continue;
            }
            $k = mb_strtolower($nome);
            if (isset($seen[$k])) {
                $errors[] = 'Nomi degli stati duplicati';
                continue;
            }
            $seen[$k] = true;
            $finale   = !empty($it['finale']);
            $finals  += $finale ? 1 : 0;
            $clean[]  = ['id' => isset($it['id']) && $it['id'] !== '' && $it['id'] !== null ? (int) $it['id'] : null, 'nome' => $nome, 'finale' => $finale];
        }
        if (!$errors && count($clean) < 2) {
            $errors[] = 'Servono almeno due stati';
        }
        if (!$errors && $finals !== 1) {
            $errors[] = 'Deve esserci esattamente uno stato finale';
        }

        $existing = [];
        foreach ($this->db->query('SELECT id, nome FROM company_status WHERE company_id = %i AND entity = %s', $companyId, $entity) as $r) {
            $existing[(int) $r['id']] = (string) $r['nome'];
        }
        if (!$errors && !$existing) {
            // company ancora sui default impliciti: li materializza per poter rinominare/eliminare
            $this->seed($companyId);
            foreach ($this->db->query('SELECT id, nome FROM company_status WHERE company_id = %i AND entity = %s', $companyId, $entity) as $r) {
                $existing[(int) $r['id']] = (string) $r['nome'];
            }
        }

        if (!$errors) {
            foreach ($clean as $c) {
                if ($c['id'] !== null && !isset($existing[$c['id']])) {
                    $errors[] = 'Stato non valido';
                    break;
                }
            }
        }

        $table = $entity;
        if (!$errors) {
            $keptIds = array_filter(array_column($clean, 'id'));
            foreach ($existing as $id => $nome) {
                if (in_array($id, $keptIds, true)) {
                    continue;
                }
                $used = (int) $this->db->queryFirstField("SELECT COUNT(*) FROM {$table} WHERE company_id = %i AND stato = %s", $companyId, $nome);
                if ($used > 0) {
                    $errors[] = I18n::t('Stato in uso, non eliminabile: {n}', ['n' => $nome]);
                }
            }
        }
        if ($errors) {
            return ['errors' => array_values(array_unique($errors)), 'data' => []];
        }

        $this->db->startTransaction();
        try {
            // Libera i nomi (vincolo di unicità) prima di rinominare: scambi di nome tra due voci
            foreach ($clean as $c) {
                if ($c['id'] !== null && $existing[$c['id']] !== $c['nome']) {
                    $this->db->update('company_status', ['nome' => '~' . $c['id'] . '~' . bin2hex(random_bytes(4))], 'id=%i', $c['id']);
                }
            }
            $keptIds = array_filter(array_column($clean, 'id'));
            foreach ($existing as $id => $nome) {
                if (!in_array($id, $keptIds, true)) {
                    $this->db->delete('company_status', 'id=%i', $id);
                }
            }
            foreach ($clean as $pos => $c) {
                $row = ['nome' => $c['nome'], 'posizione' => $pos + 1, 'finale' => $c['finale'] ? 1 : 0];
                if ($c['id'] === null) {
                    $this->db->insert('company_status', ['company_id' => $companyId, 'entity' => $entity] + $row);
                    continue;
                }
                $this->db->update('company_status', $row, 'id=%i', $c['id']);
                if ($existing[$c['id']] !== $c['nome']) {
                    $this->db->update($table, ['stato' => $c['nome']], 'company_id=%i AND stato=%s', $companyId, $existing[$c['id']]);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return ['errors' => [], 'data' => $this->list($companyId, $entity)];
    }
}
