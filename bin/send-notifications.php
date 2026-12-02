#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Digest email delle notifiche (task/issue/preventivi).
 *
 * NON va più schedulato separatamente: bin/cron-master.php (unica voce nel
 * cron di sistema) lo esegue già internamente in base a time_esecuzione
 * nella tabella `cron`. Resta qui utilizzabile a mano da riga di comando
 * (debug via SSH):
 *
 *   php /percorso/a/geco-be/bin/send-notifications.php
 *
 * Raggruppa gli eventi non ancora inviati per utente (tabella `events`,
 * `sent_date IS NULL`) e manda UN'email per utente con l'elenco, non
 * un'email per evento (digest).
 * Rispetta la preferenza `notification_mail` dell'utente.
 */

use DI\ContainerBuilder;
use Geco\Services\EventService;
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

/** @var EventService $events */
$events = $container->get(EventService::class);
/** @var MailService $mail */
$mail = $container->get(MailService::class);
/** @var CronService $cron */
$cron = $container->get(CronService::class);

const JOB_KEY = 'send-notifications';

if (!$cron->shouldRun(JOB_KEY)) {
    echo "Job disabilitato dal pannello SuperAdmin, nessuna esecuzione.\n";
    exit(0);
}

if (!$mail->isConfigured()) {
    fwrite(STDERR, "SMTP non configurato (MAIL_HOST mancante nel .env) — nessuna notifica inviata.\n");
    exit(1);
}

$cron->recordStart(JOB_KEY);
$result = $events->sendPendingDigests($mail);

echo "Completato: {$result['sent']} digest inviati, {$result['skipped']} utenti saltati (notifiche disattivate/non validi).\n";
foreach ($result['errors'] as $error) {
    fwrite(STDERR, "{$error} — riproverà al prossimo giro\n");
}

$summary = "{$result['sent']} digest inviati, {$result['skipped']} saltati.";
$cron->recordResult(JOB_KEY, empty($result['errors']), $summary);
