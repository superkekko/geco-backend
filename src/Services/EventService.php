<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;

/**
 * Genera e legge le notifiche interne (tabella `events`): quando succede
 * qualcosa di rilevante su un'entità, calcola chi deve saperlo (in base al
 * tipo) e inserisce una riga per destinatario. Il job cron `send-notifications`
 * (bin/send-notifications.php) raggruppa poi gli eventi non ancora inviati per
 * utente e manda un digest email.
 *
 * Estendere ad altri moduli: basta aggiungere un branch nel resolveRecipients()
 * per il tipo, ed eventualmente il testo corrispondente in describe().
 */
class EventService
{
    public function __construct(
        private readonly MeekroDB $db,
    ) {}

    /**
     * @param string $type       es. 'task_add', 'task_stato', 'issue_note', 'quotation_stato'
     * @param int    $entityId   id della riga nella tabella dell'entità (task/issue/quotation/...)
     * @param string $actorUsrId chi ha fatto l'azione (viene escluso dai destinatari)
     * @param string $note       testo libero opzionale (es. contenuto di una nota)
     */
    public function addEvent(string $type, int $entityId, string $actorUsrId, string $note = ''): void
    {
        $recipients = $this->resolveRecipients($type, $entityId);
        $recipients = array_unique(array_filter($recipients));
        $recipients = array_diff($recipients, [$actorUsrId]);

        if (empty($recipients)) {
            return;
        }

        ['name' => $name, 'code' => $code, 'link' => $link, 'company_id' => $companyId] = $this->describe($type, $entityId);

        foreach ($recipients as $usrId) {
            $this->db->insert('events', [
                'type'       => $type,
                'id_mex'     => $entityId,
                'code'       => $code,
                'name'       => $name,
                'link'       => $link,
                'delete'     => str_contains($type, 'delete') ? '1' : '0',
                'note'       => $note,
                'users'      => $usrId,
                'utente_ins' => $actorUsrId,
                'utente_upd' => $actorUsrId,
            ]);
        }
    }

    /**
     * Eventi non ancora inviati per un utente, già pronti per MailService::sendNotificationDigest()
     * (title/description leggibili invece del solo `type`/`code` grezzi).
     */
    public function pendingForUser(string $usrId): array
    {
        $rows = $this->db->query(
            "SELECT * FROM events WHERE users = %s AND sent_date IS NULL ORDER BY tms_ins ASC",
            $usrId
        );

        return array_map(fn($row) => [
            'id'          => $row['id'],
            'title'       => $this->humanizeTitle($row['type'], $row['name'], $row['code']),
            'description' => $this->humanizeDescription($row['type'], $row['note']),
            'link'        => $row['link'],
        ], $rows);
    }

    /** Tutti gli utenti con almeno un evento non inviato — usato dal job digest per iterare. */
    public function usersWithPending(): array
    {
        return $this->db->queryFirstColumn('SELECT DISTINCT users FROM events WHERE sent_date IS NULL');
    }

    public function markSent(array $eventIds): void
    {
        if (empty($eventIds)) {
            return;
        }
        $this->db->update('events', ['sent_date' => $this->db->sqleval('NOW()')], 'id IN %li', $eventIds);
    }

    /**
     * Invia il digest email delle notifiche in sospeso a tutti gli utenti
     * che ne hanno — logica estratta da bin/send-notifications.php per
     * essere riusabile anche da CronService::runNow() (pannello SuperAdmin).
     */
    public function sendPendingDigests(MailService $mailService): array
    {
        if (!$mailService->isConfigured()) {
            return ['sent' => 0, 'skipped' => 0, 'errors' => ['SMTP non configurato (MAIL_HOST mancante)']];
        }

        $usrIds  = $this->usersWithPending();
        $sent    = 0;
        $skipped = 0;
        $errors  = [];

        foreach ($usrIds as $usrId) {
            $user = $this->db->queryFirstRow(
                'SELECT usr_id, name, email, notification_mail, valid, lang FROM user WHERE usr_id = %s',
                $usrId
            );

            if (!$user || !$user['valid'] || !$user['notification_mail'] || empty($user['email'])) {
                $skipped++;
                continue;
            }

            // Testi delle notifiche e oggetto dell'email nella lingua del destinatario
            [$pending, $ok] = \Geco\Support\I18n::using($user['lang'] ?? null, function () use ($usrId, $user, $mailService) {
                $pending = $this->pendingForUser($usrId);
                return [$pending, empty($pending) ? null : $mailService->sendNotificationDigest($user['email'], $user['name'], $pending)];
            });
            if (empty($pending)) {
                continue;
            }

            if ($ok) {
                $this->markSent(array_column($pending, 'id'));
                $sent++;
            } else {
                $errors[] = "Invio fallito per {$user['email']}";
            }
        }

        return ['sent' => $sent, 'skipped' => $skipped, 'errors' => $errors];
    }

    // ---------------------------------------------------------------
    // Centro notifiche in-app.
    // Usa `events.read_date` (colonna dedicata, indipendente da `sent_date`
    // che riguarda solo il digest email) per tracciare letto/non letto
    // di ogni singola notifica.
    // ---------------------------------------------------------------

    public function listForUser(string $usrId, int $limit = 100): array
    {
        $rows = $this->db->query(
            "SELECT * FROM events WHERE users = %s ORDER BY tms_ins DESC LIMIT %i",
            $usrId, $limit
        );

        return array_map(fn($row) => [
            'id'          => (int) $row['id'],
            'title'       => $this->humanizeTitle($row['type'], $row['name'], $row['code']),
            'description' => $this->humanizeDescription($row['type'], $row['note']),
            'link'        => $row['link'],
            'read'        => $row['read_date'] !== null,
            'tms_ins'     => $row['tms_ins'],
        ], $rows);
    }

    public function unreadCount(string $usrId): int
    {
        return (int) $this->db->queryFirstField(
            'SELECT COUNT(1) FROM events WHERE users = %s AND read_date IS NULL', $usrId
        );
    }

    /** True se la notifica esisteva ed era del chiamante. */
    public function markRead(string $usrId, int $id): bool
    {
        $owner = $this->db->queryFirstField('SELECT users FROM events WHERE id = %i', $id);
        if ($owner !== $usrId) {
            return false;
        }
        $this->db->update('events', ['read_date' => $this->db->sqleval('NOW()')], 'id = %i AND read_date IS NULL', $id);
        return true;
    }

    /** Numero di notifiche marcate come lette. */
    public function markAllRead(string $usrId): int
    {
        $ids = $this->db->queryFirstColumn(
            'SELECT id FROM events WHERE users = %s AND read_date IS NULL', $usrId
        );
        if (empty($ids)) {
            return 0;
        }
        $this->db->update('events', ['read_date' => $this->db->sqleval('NOW()')], 'id IN %li', $ids);
        return count($ids);
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------

    /** Chi deve essere notificato, in base al tipo di entità coinvolta. */
    private function resolveRecipients(string $type, int $entityId): array
    {
        $recipients = [];

        if (str_starts_with($type, 'task')) {
            // Nota: assegnatario/manager/pmo/tecnico sono già usr_id (select nel FE), non nomi da risolvere.
            $task = $this->db->queryFirstRow('SELECT * FROM task WHERE id = %i', $entityId);
            if (!$task) return [];
            $recipients[] = $task['assegnatario'] ?? null;
            $recipients[] = $task['utente_ins'] ?? null;
            $project = $this->db->queryFirstRow('SELECT manager, pmo, tecnico FROM project WHERE id = %i', $task['id_progetto']);
            if ($project) {
                $recipients[] = $project['manager'] ?? null;
                $recipients[] = $project['pmo'] ?? null;
                $recipients[] = $project['tecnico'] ?? null;
            }
        } elseif (str_starts_with($type, 'issue')) {
            $issue = $this->db->queryFirstRow('SELECT * FROM issue WHERE id = %i', $entityId);
            if (!$issue) return [];
            $recipients[] = $issue['assegnatario'] ?? null;
            $recipients[] = $issue['utente_ins'] ?? null;
            $project = $this->db->queryFirstRow('SELECT manager, pmo, tecnico FROM project WHERE id = %i', $issue['id_progetto']);
            if ($project) {
                $recipients[] = $project['manager'] ?? null;
                $recipients[] = $project['pmo'] ?? null;
                $recipients[] = $project['tecnico'] ?? null;
            }
        } elseif (str_starts_with($type, 'quotation')) {
            $quotation = $this->db->queryFirstRow('SELECT * FROM quotation WHERE id = %i', $entityId);
            if (!$quotation) return [];
            $recipients[] = $quotation['assegnatario'] ?? null;
            $client = $this->db->queryFirstRow('SELECT assegnatario, supervisor FROM client WHERE id = %i', $quotation['client_id']);
            if ($client) {
                $recipients[] = $client['assegnatario'] ?? null;
                $recipients[] = $client['supervisor'] ?? null;
            }
        } elseif (str_starts_with($type, 'client')) {
            $client = $this->db->queryFirstRow('SELECT assegnatario, supervisor FROM client WHERE id = %i', $entityId);
            if ($client) {
                $recipients[] = $client['assegnatario'] ?? null;
                $recipients[] = $client['supervisor'] ?? null;
            }
        } elseif (str_starts_with($type, 'employee')) {
            $companyId = $this->db->queryFirstField('SELECT company_id FROM employee WHERE id = %i', $entityId);
            $recipients = $this->db->queryFirstColumn(
                "SELECT usr_id FROM user WHERE FIND_IN_SET('Human Resource', gruppo) AND company_id = %i", $companyId
            );
        } elseif (str_starts_with($type, 'invoice')) {
            $invoice = $this->db->queryFirstRow('SELECT client_id, company_id FROM invoice WHERE id = %i', $entityId);
            if ($invoice) {
                $client = $this->db->queryFirstRow('SELECT assegnatario, supervisor FROM client WHERE id = %i', $invoice['client_id']);
                if ($client) {
                    $recipients[] = $client['assegnatario'] ?? null;
                    $recipients[] = $client['supervisor'] ?? null;
                }
                $recipients = array_merge($recipients, $this->db->queryFirstColumn(
                    "SELECT usr_id FROM user WHERE FIND_IN_SET('Accounting', gruppo) AND company_id = %i", $invoice['company_id']
                ));
            }
        } elseif (str_starts_with($type, 'project')) {
            $project = $this->db->queryFirstRow('SELECT * FROM project WHERE id = %i', $entityId);
            if (!$project) return [];
            $recipients[] = $project['manager']    ?? null;
            $recipients[] = $project['pmo']        ?? null;
            $recipients[] = $project['tecnico']    ?? null;
            $recipients[] = $project['venditore']  ?? null;
            $recipients[] = $project['supervisor'] ?? null;
            $recipients[] = $project['utente_ins'] ?? null;
        } elseif (str_starts_with($type, 'schedule')) {
            // Unico caso dove il campo è davvero un nome (schedule.resource), non uno usr_id.
            $schedule = $this->db->queryFirstRow('SELECT resource, utente_ins FROM schedule WHERE id = %i', $entityId);
            if (!$schedule) return [];
            $recipients[] = $this->userByName($schedule['resource'] ?? null);
        } elseif (str_starts_with($type, 'timesheet')) {
            $timesheet = $this->db->queryFirstRow('SELECT user_id, status, company_id FROM timesheet WHERE id = %i', $entityId);
            if (!$timesheet) return [];
            if ($timesheet['status'] === 'inviato') {
                // Notifica chi può approvare (stessi ruoli di AccessService::getTimesheetIds)
                $recipients = $this->db->queryFirstColumn(
                    "SELECT usr_id FROM user
                     WHERE company_id = %i
                       AND (FIND_IN_SET('Admin', gruppo) OR FIND_IN_SET('SuperAdmin', gruppo)
                         OR FIND_IN_SET('Project Manager', gruppo) OR FIND_IN_SET('Accounting', gruppo)
                         OR FIND_IN_SET('Human Resource', gruppo))",
                    $timesheet['company_id']
                );
            } elseif ($timesheet['status'] === 'approvato') {
                // Notifica il titolare del timesheet che è stato approvato
                $recipients[] = $timesheet['user_id'] ?? null;
            }
        }

        return $recipients;
    }

    /** Solo per campi che salvano davvero un nome utente (es. schedule.resource), non uno usr_id. */
    private function userByName(?string $name): ?string
    {
        if (empty($name)) return null;
        return $this->db->queryFirstField('SELECT usr_id FROM user WHERE name = %s', $name);
    }

    private function describe(string $type, int $entityId): array
    {
        if (str_starts_with($type, 'task')) {
            $row = $this->db->queryFirstRow('SELECT nome, codice, company_id FROM task WHERE id = %i', $entityId);
            return ['name' => $row['nome'] ?? '', 'code' => $row['codice'] ?? '', 'link' => '/#/tasks/' . $entityId, 'company_id' => $row['company_id'] ?? null];
        }
        if (str_starts_with($type, 'issue')) {
            $row = $this->db->queryFirstRow('SELECT nome, codice, company_id FROM issue WHERE id = %i', $entityId);
            return ['name' => $row['nome'] ?? '', 'code' => $row['codice'] ?? '', 'link' => '/#/issues/' . $entityId, 'company_id' => $row['company_id'] ?? null];
        }
        if (str_starts_with($type, 'quotation')) {
            $row = $this->db->queryFirstRow('SELECT nome, codice, company_id FROM quotation WHERE id = %i', $entityId);
            return ['name' => $row['nome'] ?? '', 'code' => $row['codice'] ?? '', 'link' => '/#/quotations/' . $entityId, 'company_id' => $row['company_id'] ?? null];
        }
        if (str_starts_with($type, 'client')) {
            $row = $this->db->queryFirstRow('SELECT intestazione, company_id FROM client WHERE id = %i', $entityId);
            return ['name' => $row['intestazione'] ?? '', 'code' => '', 'link' => '/#/clients/' . $entityId, 'company_id' => $row['company_id'] ?? null];
        }
        if (str_starts_with($type, 'employee')) {
            $row = $this->db->queryFirstRow('SELECT nominativo, company_id FROM employee WHERE id = %i', $entityId);
            return ['name' => $row['nominativo'] ?? '', 'code' => '', 'link' => '/#/employees/' . $entityId, 'company_id' => $row['company_id'] ?? null];
        }
        if (str_starts_with($type, 'invoice')) {
            $row = $this->db->queryFirstRow('SELECT descrizione, numero, company_id FROM invoice WHERE id = %i', $entityId);
            return ['name' => $row['descrizione'] ?? '', 'code' => $row['numero'] ?? '', 'link' => '/#/invoices/' . $entityId, 'company_id' => $row['company_id'] ?? null];
        }
        if (str_starts_with($type, 'project')) {
            $row = $this->db->queryFirstRow('SELECT nome, codice, company_id FROM project WHERE id = %i', $entityId);
            return ['name' => $row['nome'] ?? '', 'code' => $row['codice'] ?? '', 'link' => '/#/projects/' . $entityId, 'company_id' => $row['company_id'] ?? null];
        }
        if (str_starts_with($type, 'schedule')) {
            $row = $this->db->queryFirstRow('SELECT resource, company_id FROM schedule WHERE id = %i', $entityId);
            return ['name' => $row['resource'] ?? '', 'code' => '', 'link' => '/#/schedule', 'company_id' => $row['company_id'] ?? null];
        }
        if (str_starts_with($type, 'timesheet')) {
            $row = $this->db->queryFirstRow('SELECT period, user_id, company_id FROM timesheet WHERE id = %i', $entityId);
            return ['name' => ($row['period'] ?? '') . ' — ' . ($row['user_id'] ?? ''), 'code' => '', 'link' => '/#/timesheets/' . $entityId, 'company_id' => $row['company_id'] ?? null];
        }

        return ['name' => '', 'code' => '', 'link' => '/', 'company_id' => null];
    }

    private function humanizeTitle(string $type, string $name, string $code): string
    {
        $codePart = $code ? "{$code} — " : '';

        return match (true) {
            $type === 'task_add'        => \Geco\Support\I18n::t('Nuovo task:') . " {$codePart}{$name}",
            $type === 'task_stato'      => \Geco\Support\I18n::t('Task aggiornato:') . " {$codePart}{$name}",
            $type === 'task_note'       => \Geco\Support\I18n::t('Nuova nota su task:') . " {$codePart}{$name}",
            $type === 'issue_add'       => \Geco\Support\I18n::t('Nuova issue:') . " {$codePart}{$name}",
            $type === 'issue_stato'     => \Geco\Support\I18n::t('Issue aggiornata:') . " {$codePart}{$name}",
            $type === 'issue_note'      => \Geco\Support\I18n::t('Nuova nota su issue:') . " {$codePart}{$name}",
            $type === 'quotation_stato' => \Geco\Support\I18n::t('Preventivo aggiornato:') . " {$codePart}{$name}",
            $type === 'client_add'      => \Geco\Support\I18n::t('Nuovo cliente:') . " {$name}",
            $type === 'client_stato'    => \Geco\Support\I18n::t('Cliente aggiornato:') . " {$name}",
            $type === 'client_note'     => \Geco\Support\I18n::t('Nuova nota su cliente:') . " {$name}",
            $type === 'invoice_add'     => \Geco\Support\I18n::t('Nuova fattura:') . " {$codePart}{$name}",
            $type === 'invoice_stato'   => \Geco\Support\I18n::t('Fattura aggiornata:') . " {$codePart}{$name}",
            $type === 'employee_add'    => \Geco\Support\I18n::t('Nuovo dipendente:') . " {$name}",
            $type === 'employee_stato'  => \Geco\Support\I18n::t('Dipendente aggiornato:') . " {$name}",
            $type === 'employee_note'   => \Geco\Support\I18n::t('Nuova nota su dipendente:') . " {$name}",
            $type === 'project_add'     => \Geco\Support\I18n::t('Nuovo progetto:') . " {$codePart}{$name}",
            $type === 'project_stato'   => \Geco\Support\I18n::t('Progetto aggiornato:') . " {$codePart}{$name}",
            $type === 'schedule_add'    => \Geco\Support\I18n::t('Nuova pianificazione per') . " {$name}",
            $type === 'timesheet_stato' => \Geco\Support\I18n::t('Timesheet') . " {$name}",
            default                     => "{$codePart}{$name}",
        };
    }

    private function humanizeDescription(string $type, string $note): string
    {
        if (!empty($note)) {
            return $note;
        }
        return \Geco\Support\I18n::t(match (true) {
            str_starts_with($type, 'task')       => 'C\'è un aggiornamento sul task.',
            str_starts_with($type, 'issue')      => 'C\'è un aggiornamento sulla issue.',
            str_starts_with($type, 'quotation')  => 'Lo stato del preventivo è cambiato.',
            str_starts_with($type, 'client')     => 'C\'è un aggiornamento sul cliente.',
            str_starts_with($type, 'invoice')    => 'C\'è un aggiornamento sulla fattura.',
            str_starts_with($type, 'employee')   => 'C\'è un aggiornamento sul dipendente.',
            str_starts_with($type, 'project')    => 'C\'è un aggiornamento sul progetto.',
            str_starts_with($type, 'schedule')   => 'È stata aggiunta una nuova pianificazione che ti riguarda.',
            $type === 'timesheet_stato'          => 'Un timesheet richiede la tua attenzione.',
            default                              => 'C\'è un aggiornamento.',
        });
    }
}
