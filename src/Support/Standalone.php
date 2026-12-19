<?php

declare(strict_types=1);

namespace Geco\Support;

use MeekroDB;

/**
 * Modalità standalone (installazione mono-company, STANDALONE=1 nel .env).
 *
 * Una sola company e nessun SuperAdmin: i parametri che nel SaaS sono riservati al SuperAdmin
 * (anagrafica company, lingua/valuta, pannello Cron) sono gestiti dall'Admin della company;
 * sono nascosti/disattivati i flussi SaaS (creazione company, fatture di abbonamento, posti).
 *
 * È una modalità di installazione, non di dati: se il database contiene già più company o un
 * SuperAdmin (cioè è un'installazione SaaS) l'app NON si avvia (verify()). Per passare da
 * SaaS a standalone si esportano i dati e si reinstalla; da standalone a SaaS basta togliere
 * STANDALONE e creare il SuperAdmin con bin/seed-first-superadmin.php.
 */
final class Standalone
{
    public static function enabled(): bool
    {
        $v = strtolower(trim((string) ($_ENV['STANDALONE'] ?? '')));
        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    /** Messaggio d'errore (italiano) se il database non è compatibile con la modalità standalone, altrimenti null. */
    public static function verify(MeekroDB $db): ?string
    {
        $companies = (int) $db->queryFirstField('SELECT COUNT(*) FROM company');
        if ($companies > 1) {
            return "STANDALONE=1 ma il database contiene {$companies} company: è un'installazione SaaS";
        }
        $super = (int) $db->queryFirstField("SELECT COUNT(*) FROM user WHERE FIND_IN_SET('SuperAdmin', gruppo)");
        if ($super > 0) {
            return "STANDALONE=1 ma esiste un utente SuperAdmin: è un'installazione SaaS";
        }
        return null;
    }
}
