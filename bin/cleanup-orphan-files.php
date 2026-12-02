#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Ripulisce i file orfani in data/upload.
 *
 * I vari *Service::delete() si limitano a marcare `files.deleted = 1` a DB
 * senza toccare il disco. Questo script:
 *
 *   1) rimuove dal filesystem i file già marcati deleted=1;
 *   2) come rete di sicurezza, marca deleted=1 (e rimuove dal disco) i file
 *      il cui record collegato (reference/id_reference) non esiste più.
 *
 * Vedi Geco\Services\FileService::cleanupOrphans() per il dettaglio.
 *
 * NON va più schedulato separatamente: bin/cron-master.php (unica voce nel
 * cron di sistema) lo esegue già internamente in base a time_esecuzione
 * nella tabella `cron`. Resta qui utilizzabile a mano da riga di comando
 * (debug via SSH):
 *
 *   php /percorso/a/geco-be/bin/cleanup-orphan-files.php
 */

use DI\ContainerBuilder;
use Geco\Services\FileService;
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

/** @var FileService $fileService */
$fileService = $container->get(FileService::class);
/** @var CronService $cron */
$cron = $container->get(CronService::class);

const JOB_KEY = 'cleanup-orphan-files';

// Rispetta l'abilitazione impostata dal pannello SuperAdmin (tabella `cron`)
// — la schedulazione resta quella del cron di sistema, questo script
// diventa un no-op quando disabilitato da UI.
if (!$cron->shouldRun(JOB_KEY)) {
    echo "Job disabilitato dal pannello SuperAdmin, nessuna esecuzione.\n";
    exit(0);
}

$cron->recordStart(JOB_KEY);
$stats = $fileService->cleanupOrphans();

echo "Pulizia file orfani completata:\n";
echo "  File rimossi dal disco:        {$stats['disk_files_removed']}\n";
echo "  Record marcati deleted:        {$stats['newly_marked_deleted']}\n";
echo "  Già assenti dal disco:         {$stats['already_missing']}\n";
echo "  Reference sconosciuti:         {$stats['unknown_reference']}\n";

$summary = "{$stats['disk_files_removed']} file rimossi, {$stats['newly_marked_deleted']} record marcati.";

if (!empty($stats['errors'])) {
    fwrite(STDERR, "Errori:\n");
    foreach ($stats['errors'] as $error) {
        fwrite(STDERR, "  - {$error}\n");
    }
    $cron->recordResult(JOB_KEY, false, $summary . ' Errori: ' . implode('; ', $stats['errors']));
    exit(1);
}

$cron->recordResult(JOB_KEY, true, $summary);
exit(0);
