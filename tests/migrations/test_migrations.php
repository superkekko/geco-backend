<?php
declare(strict_types=1);

/**
 * Test del Migrator su un database temporaneo "vecchio" (senza id_invoice, bic,
 * banca e schema_migrations). Variabili: DB_HOST, DB_PORT, DB_USER, DB_PASSWORD.
 *   php tests/migrations/test_migrations.php
 */
require __DIR__ . '/../../vendor/autoload.php';

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : '';
$name = 'geco_migration_test';

$fails = 0;
function check(string $label, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok ? '' : " ($extra)") . PHP_EOL;
    $fails += $ok ? 0 : 1;
}

$root = new MeekroDB("mysql:host=$host;port=$port", $user, $pass);
$root->query("DROP DATABASE IF EXISTS $name");
$root->query("CREATE DATABASE $name CHARACTER SET utf8mb4");
$cmd = sprintf('mysql -h%s -P%d -u%s %s %s < %s 2>&1', escapeshellarg($host), $port, escapeshellarg($user),
    $pass !== '' ? '-p' . escapeshellarg($pass) : '', $name, escapeshellarg(__DIR__ . '/../../sql/00-fresh-install.sql'));
exec($cmd, $out, $rc);

$db = new MeekroDB("mysql:host=$host;port=$port;dbname=$name", $user, $pass);
$migrator = new \Geco\Support\Migrator($db, __DIR__ . '/../../sql/migrations');

// Schema nuovo: niente da applicare
check('fresh-install: nessuna migrazione da applicare', $migrator->pending() === [], implode(',', $migrator->pending()));

// Si porta il DB allo stato "vecchio"
$db->query('ALTER TABLE project_avanzamento DROP KEY id_invoice, DROP COLUMN id_invoice');
$db->query('ALTER TABLE company DROP COLUMN bic, DROP COLUMN banca');
$db->query('DROP TABLE schema_migrations');
check('DB vecchio: tutte le migrazioni risultano da applicare', count($migrator->pending()) === count($migrator->available()) && count($migrator->available()) >= 3);

// Dati preesistenti: una riga di ricavo creata prima della colonna (match univoco) e una ambigua
$db->query("SET sql_mode=''");
$db->query("INSERT INTO invoice (id, company_id, client_id, status, numero, tipo_doc) VALUES (901,1,1,'confermata','M1','Fattura'),(902,1,1,'confermata','M2','Fattura'),(903,1,1,'confermata','M3','Fattura')");
$db->query("INSERT INTO invoice_detail (invoice_id, id_progetto, codice, descrizione, imponibile) VALUES (901,7,'A','Univoca',10),(902,7,'B','Doppia',10),(903,7,'B','Doppia',10)");
$db->query("INSERT INTO project_avanzamento (id_progetto,codice,voce,tipologia,rapportino,data,importo,utente_ins,utente_upd) VALUES (7,'A','Univoca','fatture',0,'2026-01-01',10,'t','t'),(7,'B','Doppia','fatture',0,'2026-01-01',10,'t','t')");
// (la tabella project_avanzamento ora non ha ancora id_invoice: lo aggiunge la migrazione)

$done = $migrator->run();
check('run: applica tutte le migrazioni', count($done) === count($migrator->available()), implode(',', $done));
check('colonna id_invoice creata', (int) $db->queryFirstField("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=%s AND table_name='project_avanzamento' AND column_name='id_invoice'", $name) === 1);
check('colonne bic e banca create', (int) $db->queryFirstField("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=%s AND table_name='company' AND column_name IN ('bic','banca')", $name) === 2);
check('backfill: riga univoca collegata alla fattura', (int) $db->queryFirstField("SELECT id_invoice FROM project_avanzamento WHERE voce='Univoca'") === 901);
check('backfill: riga ambigua lasciata vuota', $db->queryFirstField("SELECT id_invoice FROM project_avanzamento WHERE voce='Doppia'") === null);
check('seconda esecuzione: nulla da fare', $migrator->run() === [] && $migrator->pending() === []);

// Idempotenza: DB con la colonna già presente ma migrazione non registrata
$db->query("DELETE FROM schema_migrations WHERE name LIKE '0002%'");
check('migrazione già applicata a mano: nessun errore', $migrator->run() === ['0002_company_bic_banca']);

$root->query("DROP DATABASE $name");
echo $fails === 0 ? "OK\n" : "$fails FALLITI\n";
exit($fails === 0 ? 0 : 1);
