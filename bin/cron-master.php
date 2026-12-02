#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Cron master — l'UNICA voce da schedulare nel cron di sistema, ogni minuto:
 *
 *   * * * * * php /percorso/a/geco-be/bin/cron-master.php
 *
 * Legge il registro job (tabella `cron`, gestito dal pannello SuperAdmin
 * "Cron"), controlla per ognuno se l'espressione time_esecuzione combacia
 * col minuto corrente (o se è stato marcato "esegui una volta" dal
 * pannello) e in quel caso lo esegue DIRETTAMENTE IN PROCESSO — nessuno
 * spawn di sotto-processi né tracking di PID: chiama la stessa logica del
 * pulsante "Esegui ora" (CronService::runNow()), quindi tutta
 * l'"intelligenza" di pianificazione vive nel programma/DB, non in tante
 * voci separate del cron di sistema.
 *
 * Gli script bin/cleanup-orphan-files.php, bin/send-pending-mail.php e
 * bin/send-notifications.php restano disponibili per l'esecuzione manuale
 * da riga di comando (utile per debug via SSH), ma NON vanno più schedulati
 * separatamente: lo fa già questo script per loro.
 */

use DI\ContainerBuilder;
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

/** @var CronService $cron */
$cron = $container->get(CronService::class);

$results = $cron->dispatchDue();

if (empty($results)) {
    // Non stampa nulla nel caso comune (nessun job dovuto in questo minuto),
    // per non riempire il log di sistema con un'esecuzione al minuto.
    exit(0);
}

$hasError = false;
foreach ($results as $jobKey => $result) {
    echo "[{$jobKey}] " . ($result['success'] ? 'OK' : 'ERRORE') . ": {$result['message']}\n";
    if (!$result['success']) {
        $hasError = true;
    }
}

exit($hasError ? 1 : 0);
