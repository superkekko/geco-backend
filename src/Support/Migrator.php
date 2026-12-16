<?php
declare(strict_types=1);

namespace Geco\Support;

use MeekroDB;

/**
 * Migrazioni del database.
 *
 * Ogni modifica allo schema (nuove colonne, indici, tabelle) ha un file in
 * sql/migrations/ (NNNN_descrizione.sql, applicati in ordine). Le migrazioni
 * già eseguite sono registrate nella tabella schema_migrations. Al primo accesso
 * dopo un aggiornamento le mancanti vengono applicate in automatico (vedi
 * public/index.php); in alternativa: php bin/migrate.php.
 *
 * Gli script devono essere idempotenti (ADD COLUMN IF NOT EXISTS, ...): se la
 * modifica è già presente — DB creato da un fresh-install più recente — gli
 * errori "già esiste" (1060 colonna, 1061 indice, 1050 tabella) sono ignorati.
 */
final class Migrator
{
    private const LOCK_NAME = 'geco_migrations';
    private const IGNORABLE = [1050, 1060, 1061];

    public function __construct(private MeekroDB $db, private string $dir) {}

    /** @return string[] nomi dei file di migrazione (senza estensione), in ordine */
    public function available(): array
    {
        $names = [];
        foreach (glob(rtrim($this->dir, '/\\') . '/*.sql') ?: [] as $file) {
            $names[] = basename($file, '.sql');
        }
        sort($names, SORT_STRING);
        return $names;
    }

    /** @return string[] migrazioni già applicate */
    public function applied(): array
    {
        try {
            return array_map('strval', $this->db->queryFirstColumn('SELECT name FROM schema_migrations'));
        } catch (\MeekroDBException $e) {
            if (self::errno($e) === 1146) { // tabella non ancora creata
                return [];
            }
            throw $e;
        }
    }

    /** @return string[] migrazioni da applicare */
    public function pending(): array
    {
        return array_values(array_diff($this->available(), $this->applied()));
    }

    /**
     * Applica le migrazioni mancanti. Ritorna i nomi di quelle eseguite.
     * Lancia MigrationException se una fallisce (quella e le successive restano da applicare).
     *
     * @return string[]
     */
    public function run(): array
    {
        // Controllo veloce (una sola query) per il caso normale: niente da fare.
        if ($this->pending() === []) {
            return [];
        }

        // Un solo processo alla volta: le altre richieste attendono e poi trovano tutto fatto.
        $got = (int) $this->db->queryFirstField('SELECT GET_LOCK(%s, 60)', self::LOCK_NAME);
        if ($got !== 1) {
            throw new MigrationException('Impossibile ottenere il lock delle migrazioni');
        }

        $done = [];
        try {
            $this->db->query(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    name varchar(190) NOT NULL PRIMARY KEY,
                    applied_at timestamp NOT NULL DEFAULT current_timestamp()
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );

            foreach ($this->pending() as $name) { // riletto dentro il lock
                $this->apply($name);
                $this->db->insertIgnore('schema_migrations', ['name' => $name]);
                $done[] = $name;
            }
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(%s)', self::LOCK_NAME);
        }

        return $done;
    }

    private function apply(string $name): void
    {
        $sql = file_get_contents(rtrim($this->dir, '/\\') . '/' . $name . '.sql');
        if ($sql === false) {
            throw new MigrationException("Migrazione {$name}: file non leggibile");
        }
        foreach ($this->statements($sql) as $statement) {
            try {
                $this->db->query($statement);
            } catch (\MeekroDBException $e) {
                if (in_array(self::errno($e), self::IGNORABLE, true)) {
                    continue; // già presente
                }
                throw new MigrationException("Migrazione {$name} fallita: " . $e->getMessage(), 0, $e);
            }
        }
    }

    /** Codice d'errore MySQL/MariaDB (MeekroDB lo nasconde nell'eccezione PDO precedente). */
    private static function errno(\Throwable $e): int
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof \PDOException && isset($x->errorInfo[1])) {
                return (int) $x->errorInfo[1];
            }
        }
        return preg_match('/:\s(\d{4})\s/', $e->getMessage(), $m) ? (int) $m[1] : 0;
    }

    /** Divide lo script in istruzioni (separate da ";" a fine riga), ignorando i commenti "--". */
    private function statements(string $sql): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $sql) as $line) {
            if (str_starts_with(ltrim($line), '--')) {
                continue;
            }
            $lines[] = $line;
        }
        $out = [];
        foreach (preg_split('/;\s*(?:\R|$)/', implode("\n", $lines)) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $out[] = $statement;
            }
        }
        return $out;
    }
}
