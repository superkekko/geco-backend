#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Riprova l'invio delle email di primo accesso / reset password che erano
 * fallite al momento della richiesta (reset_link_sent = 0, token ancora
 * valido).
 *
 * Nota: nel flusso normale l'email parte SUBITO, in modo sincrono, dentro
 * la richiesta HTTP che crea l'utente o richiede il reset (vedi AuthService,
 * UserService, CompanyService). Questo script serve solo come rete di
 * sicurezza per i casi in cui l'invio sincrono è fallito (SMTP giù, timeout).
 *
 * NON va più schedulato separatamente: bin/cron-master.php (unica voce nel
 * cron di sistema) lo esegue già internamente in base a time_esecuzione
 * nella tabella `cron`. Resta qui utilizzabile a mano da riga di comando
 * (debug via SSH):
 *
 *   php /percorso/a/geco-be/bin/send-pending-mail.php
 */

use DI\ContainerBuilder;
use Geco\Services\MailService;
use Geco\Services\CronService;

require __DIR__ . '/../vendor/autoload.php';

$dotenv = __DIR__ . '/../.env';
if (file_exists($dotenv)) {
    foreach (parse_ini_file($dotenv) as $key => $value) {
        $_ENV[$key] = $value;
    }
}

$containerBuilder = new ContainerBuilder();
$dependencies = require __DIR__ . '/../config/dependencies.php';
$dependencies($containerBuilder);
$container = $containerBuilder->build();

/** @var MailService $mail */
$mail = $container->get(MailService::class);
/** @var CronService $cron */
$cron = $container->get(CronService::class);

const JOB_KEY = 'send-pending-mail';

if (!$cron->shouldRun(JOB_KEY)) {
    echo "Job disabilitato dal pannello SuperAdmin, nessuna esecuzione.\n";
    exit(0);
}

if (!$mail->isConfigured()) {
    fwrite(STDERR, "SMTP non configurato (MAIL_HOST mancante nel .env) — nessun invio in sospeso.\n");
    exit(1);
}

$cron->recordStart(JOB_KEY);
$result = $mail->sendPendingMail();

echo "Completato: {$result['sent']}/{$result['total']} email inviate.\n";
foreach ($result['errors'] as $error) {
    fwrite(STDERR, "{$error} — riproverà al prossimo giro\n");
}

$summary = "{$result['sent']}/{$result['total']} email inviate.";
$cron->recordResult(JOB_KEY, empty($result['errors']), $summary);
