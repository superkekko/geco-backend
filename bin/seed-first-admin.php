#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Bootstrap di un'installazione STANDALONE (mono-company, STANDALONE=1 nel .env):
 * crea l'unica company e il suo primo Admin — da eseguire UNA SOLA VOLTA, dopo aver creato
 * lo schema del database. Equivalente di bin/seed-first-superadmin.php per l'uso SaaS.
 *
 * Come per gli altri utenti non c'è nessuna password in chiaro: l'Admin riceve il link di
 * primo accesso via email, oppure viene stampato a terminale se l'SMTP non è configurato.
 *
 * Uso:
 *   php bin/seed-first-admin.php <usr_id> "<nome>" <email> "<ragione sociale>" [--lingua=it|en] [--piva=...] [--pec=...] [--valuta=EUR|USD]
 *
 * Esempio:
 *   php bin/seed-first-admin.php admin "Mario Rossi" mario@example.com "Rossi S.r.l." --piva=IT01234567890 --pec=rossi@pec.it
 *   php bin/seed-first-admin.php admin "Jane Smith" jane@example.com "Smith Ltd" --lingua=en --valuta=USD
 *
 * Le company italiane (--lingua=it, default) richiedono P.IVA e PEC (fatturazione elettronica SDI).
 */

use DI\ContainerBuilder;
use Geco\Services\CompanyService;
use Geco\Support\Standalone;

require __DIR__ . '/../vendor/autoload.php';

\Geco\Support\Env::load(__DIR__ . '/../.env');

$positional = [];
$opts       = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    } else {
        $positional[] = $arg;
    }
}
[$usrId, $name, $email, $companyName] = $positional + [null, null, null, null];

if (!$usrId || !$name || !$email || !$companyName) {
    fwrite(STDERR, "Uso: php bin/seed-first-admin.php <usr_id> \"<nome>\" <email> \"<ragione sociale>\" [--lingua=it|en] [--piva=...] [--pec=...] [--valuta=EUR|USD]\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Email non valida: {$email}\n");
    exit(1);
}
if (!Standalone::enabled()) {
    fwrite(STDERR, "Imposta STANDALONE=1 nel file .env prima di eseguire questo script (installazione mono-company).\n");
    fwrite(STDERR, "Per un'installazione SaaS usa invece bin/seed-first-superadmin.php.\n");
    exit(1);
}

$containerBuilder = new ContainerBuilder();
$dependencies = require __DIR__ . '/../config/dependencies.php';
$dependencies($containerBuilder);
$container = $containerBuilder->build();

/** @var \MeekroDB $db */
$db = $container->get(\MeekroDB::class);

// Idempotenza e coerenza con la modalità standalone
if ((int) $db->queryFirstField('SELECT COUNT(*) FROM company') > 0) {
    fwrite(STDERR, "Esiste già una company: in modalità standalone ce n'è una sola, questo script va eseguito una sola volta.\n");
    exit(1);
}
if (($err = Standalone::verify($db)) !== null) {
    fwrite(STDERR, $err . "\n");
    exit(1);
}

/** @var CompanyService $companies */
$companies = $container->get(CompanyService::class);

$data = [
    'name'           => $companyName,
    'reference_user' => $usrId,
    'reference_name' => $name,
    'reference_mail' => $email,
    'lingua'         => $opts['lingua'] ?? 'it',
    'valuta'         => $opts['valuta'] ?? 'EUR',
    'piva'           => $opts['piva'] ?? '',
    'pec'            => $opts['pec'] ?? '',
    'stato'          => 'Attiva',
];

$errors = $companies->validate($data);
if ($errors) {
    fwrite(STDERR, "Dati non validi:\n  - " . implode("\n  - ", $errors) . "\n");
    exit(1);
}

$result = $companies->create($data, ['usr_id' => $usrId]);
if (!$result['success']) {
    fwrite(STDERR, $result['message'] . "\n");
    exit(1);
}

echo "Company '{$companyName}' e Admin '{$usrId}' creati.\n";

$token = (string) $db->queryFirstField('SELECT token_reset FROM user WHERE usr_id = %s', $usrId);
$sent  = (int) $db->queryFirstField('SELECT reset_link_sent FROM user WHERE usr_id = %s', $usrId);
if ($sent === 1) {
    echo "Email di primo accesso inviata a {$email}.\n";
    exit(0);
}

$appUrl = rtrim($_ENV['APP_URL'] ?? '', '/');
echo "Link di primo accesso (valido 24 ore):\n";
echo "  {$appUrl}/#/recupera-password/{$token}\n";
