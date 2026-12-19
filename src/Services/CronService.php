<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;
use Psr\Log\LoggerInterface;
use Geco\Support\CronExpression;

/**
 * Registro e scheduler dei job per il pannello "Cron" del SuperAdmin.
 * Non vengono spawnati processi esterni né tracciati PID (richiederebbe
 * permessi exec/kill non banali su hosting condiviso). Nel cron di sistema
 * va schedulata UNA SOLA voce (bin/cron-master.php, ogni minuto): questa classe legge il registro
 * (tabella `cron`), decide quali job sono "dovuti" in base a
 * time_esecuzione (dispatchDue(), chiamato dal master) e li esegue
 * direttamente in processo (runNow(), la stessa chiamata anche da "Esegui
 * ora" nel pannello) — tutta la pianificazione vive quindi nel programma/DB,
 * non in N voci separate del cron di sistema.
 */
class CronService
{
    public function __construct(
        private readonly MeekroDB $db,
        private readonly FileService $fileService,
        private readonly MailService $mailService,
        private readonly EventService $eventService,
        private readonly CompanyService $companyService,
        private readonly ProjectForecastService $projectForecastService,
        private readonly LoggerInterface $logger,
    ) {}

    public function listJobs(): array
    {
        // In modalità standalone non ci sono fatture di abbonamento SaaS: il job non è mostrato né eseguito
        if (\Geco\Support\Standalone::enabled()) {
            return $this->db->query("SELECT * FROM cron WHERE job_key <> 'generate-saas-invoices' ORDER BY descrizione ASC");
        }
        return $this->db->query('SELECT * FROM cron ORDER BY descrizione ASC');
    }

    public function setEnabled(string $jobKey, bool $enabled): array
    {
        $job = $this->db->queryFirstRow('SELECT id FROM cron WHERE job_key = %s', $jobKey);
        if (!$job) {
            return ['success' => false, 'message' => 'Job non trovato'];
        }

        $this->db->update('cron', ['abilitato' => $enabled ? 1 : 0], 'job_key=%s', $jobKey);
        return ['success' => true, 'data' => $this->listJobs()];
    }

    /**
     * Esegue il job SUBITO, in modo sincrono, nello stesso processo PHP
     * della richiesta HTTP — invece di aspettare il prossimo giro del cron
     * di sistema. Adatto perché i job attuali sono operazioni brevi
     * (pulizia file, invio di poche email) che finiscono in pochi secondi;
     * se in futuro un job diventasse lungo/pesante andrebbe ripensato con
     * una coda asincrona invece di bloccare la richiesta.
     */
    public function runNow(string $jobKey): array
    {
        $job = $this->db->queryFirstRow('SELECT id FROM cron WHERE job_key = %s', $jobKey);
        if (!$job) {
            return ['success' => false, 'message' => 'Job non trovato'];
        }

        $registry = $this->jobRegistry();
        if (!isset($registry[$jobKey])) {
            return ['success' => false, 'message' => 'Job non eseguibile da qui'];
        }

        $this->recordStart($jobKey);

        try {
            $result  = $registry[$jobKey]();
            $summary = $this->summarize($jobKey, $result);
            $this->recordResult($jobKey, true, $summary);
            return ['success' => true, 'message' => $summary, 'data' => $result];
        } catch (\Throwable $e) {
            $this->logger->error('cron runNow fallito', ['job' => $jobKey, 'error' => $e->getMessage()]);
            $this->recordResult($jobKey, false, $e->getMessage());
            return ['success' => false, 'message' => 'Esecuzione fallita: ' . $e->getMessage()];
        }
    }

    // ---------------------------------------------------------------
    // Cron master — un'unica voce nel cron di sistema (bin/cron-master.php,
    // schedulato ogni minuto) invoca questo metodo, che decide da solo quali
    // job sono "dovuti" in base a time_esecuzione e li esegue in processo
    // (stessa runNow() usata dal pulsante "Esegui ora"). Tutta la logica di
    // pianificazione vive quindi nell'app/DB, non in N voci separate nel
    // cron di sistema.
    // ---------------------------------------------------------------
    public function dispatchDue(): array
    {
        $now = new \DateTimeImmutable();
        $results = [];

        foreach ($this->listJobs() as $job) {
            // Difesa contro sovrapposizioni: se risulta ancora "running" ma
            // non abbastanza di recente da essere credibile, probabilmente
            // uno script precedente è crashato senza aggiornare lo stato —
            // in quel caso non lo considero un blocco.
            if ($job['stato'] === 'running' && !$this->isStale($job)) {
                continue;
            }

            if (!$this->isDue($job, $now)) {
                continue;
            }

            $results[$job['job_key']] = $this->runNow($job['job_key']);
        }

        return $results;
    }

    private function isDue(array $job, \DateTimeInterface $now): bool
    {
        if ((bool) $job['esecuzione_singola']) {
            return true;
        }
        if (!$job['abilitato']) {
            return false;
        }
        return CronExpression::matches((string) ($job['time_esecuzione'] ?? ''), $now);
    }

    /** Un job "running" da più di 30 minuti è quasi certamente crashato senza aggiornare lo stato. */
    private function isStale(array $job): bool
    {
        if (empty($job['ultima_esecuzione_start'])) {
            return true;
        }
        $started = strtotime((string) $job['ultima_esecuzione_start']);
        return $started === false || (time() - $started) > 30 * 60;
    }

    // ---------------------------------------------------------------
    // Usati dagli script bin/*.php lanciati dal cron di sistema
    // ---------------------------------------------------------------

    public function shouldRun(string $jobKey): bool
    {
        $row = $this->db->queryFirstRow('SELECT abilitato, esecuzione_singola FROM cron WHERE job_key = %s', $jobKey);
        if (!$row) {
            return true; // job non ancora registrato: non blocca l'esecuzione
        }
        return (bool) $row['abilitato'] || (bool) $row['esecuzione_singola'];
    }

    public function recordStart(string $jobKey): void
    {
        $this->db->update('cron', [
            'stato'                   => 'running',
            'ultima_esecuzione_start' => $this->db->sqleval('NOW()'),
            'esecuzione_singola'      => 0, // consuma il flag "esegui una volta"
        ], 'job_key=%s', $jobKey);
    }

    public function recordResult(string $jobKey, bool $ok, string $summary): void
    {
        $this->db->update('cron', [
            'stato'                 => $ok ? 'ok' : 'error',
            'ultima_esecuzione_end' => $this->db->sqleval('NOW()'),
            'ultimo_esito'          => mb_substr($summary, 0, 2000),
        ], 'job_key=%s', $jobKey);
    }

    // ---------------------------------------------------------------
    // Registro job -> logica eseguibile (per "Esegui ora")
    // ---------------------------------------------------------------
    private function jobRegistry(): array
    {
        return [
            'cleanup-orphan-files'    => fn() => $this->fileService->cleanupOrphans(),
            'send-pending-mail'       => fn() => $this->mailService->sendPendingMail(),
            'send-notifications'      => fn() => $this->eventService->sendPendingDigests($this->mailService),
            'generate-saas-invoices'  => fn() => $this->companyService->generateDueSubscriptionInvoices(),
            'purge-project-forecasts' => fn() => $this->projectForecastService->purgeDue(),
        ];
    }

    private function summarize(string $jobKey, array $result): string
    {
        return match ($jobKey) {
            'cleanup-orphan-files'   => "{$result['disk_files_removed']} file rimossi dal disco, {$result['newly_marked_deleted']} record marcati come cancellati.",
            'send-pending-mail'      => "{$result['sent']}/{$result['total']} email inviate.",
            'send-notifications'     => "{$result['sent']} digest inviati, {$result['skipped']} utenti saltati.",
            'generate-saas-invoices' => "{$result['generated']} fatture generate" . ($result['generated'] ? ' (' . implode(', ', $result['companies']) . ')' : '') . ", {$result['skipped']} company saltate (nessuna fattura pregressa).",
            'purge-project-forecasts' => "{$result['deleted']} voci previsionali scadute ripulite" . ($result['companies'] ? ' (' . implode(', ', $result['companies']) . ')' : ' (nessuna company con scadenza oggi)') . '.',
            default                  => 'Completato.',
        };
    }
}