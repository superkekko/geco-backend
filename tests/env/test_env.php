<?php
// Test del lettore .env: php tests/env/test_env.php
declare(strict_types=1);
require __DIR__ . '/../../src/Support/Env.php';
use Geco\Support\Env;

$fail = 0;
function check(string $n, mixed $got, mixed $want): void { global $fail; if ($got !== $want) { $fail++; echo "FAIL $n\n  atteso: " . var_export($want, true) . "\n  ottenuto: " . var_export($got, true) . "\n"; } }

$v = Env::parse(<<<'ENV'
# commento
APP_ENV=development
DB_HOST=localhost        # commento finale
DB_PASSWORD=p=ss|w0rd!?(x)#nospace
JWT_SECRET=a=b==c|d$e&f%g
QUOTED="con # cancelletto e \"apici\" e \\ backslash"
SINGLE='letterale \n $x # non commento'
EMPTY=
export EXPORTED=si
FLAG=false
SPACED =  valore con spazi   
MAIL_PASSWORD="abc"def
BROKEN="non chiuso
[sezione]
riga senza uguale
1BAD=x
ENV);
check('semplice', $v['APP_ENV'], 'development');
check('commento finale', $v['DB_HOST'], 'localhost');
check('simboli nella password', $v['DB_PASSWORD'], 'p=ss|w0rd!?(x)#nospace');
check('segreto con = | $ & %', $v['JWT_SECRET'], 'a=b==c|d$e&f%g');
check('doppi apici', $v['QUOTED'], 'con # cancelletto e "apici" e \ backslash');
check('apici singoli', $v['SINGLE'], 'letterale \n $x # non commento');
check('vuoto', $v['EMPTY'], '');
check('export', $v['EXPORTED'], 'si');
check('nessuna conversione di tipo', $v['FLAG'], 'false');
check('spazi attorno a =', $v['SPACED'], 'valore con spazi');
check('apice chiuso poi altro testo', $v['MAIL_PASSWORD'], 'abc');
check('apice non chiuso = testo', $v['BROKEN'], '"non chiuso');
check('righe invalide ignorate', array_key_exists('1BAD', $v) || array_key_exists('riga senza uguale', $v), false);

// load(): le variabili vuote non vengono impostate (valgono i default)
$tmp = tempnam(sys_get_temp_dir(), 'env'); file_put_contents($tmp, "UPLOAD_PATH=\nFOO_SET=x\n"); unset($_ENV['UPLOAD_PATH'], $_ENV['FOO_SET']); Env::load($tmp); unlink($tmp);
check('load: vuoto non impostato', array_key_exists('UPLOAD_PATH', $_ENV), false);
check('load: valore impostato', $_ENV['FOO_SET'] ?? null, 'x');

// .env.example deve essere leggibile e completo
$ex = Env::parse(file_get_contents(__DIR__ . '/../../.env.example'));
check('.env.example: DB_PORT', $ex['DB_PORT'] ?? null, '3306');
check('.env.example: MAIL_ENCRYPTION senza commento', $ex['MAIL_ENCRYPTION'] ?? null, 'tls');

echo $fail === 0 ? "OK\n" : "$fail test falliti\n";
exit($fail === 0 ? 0 : 1);
