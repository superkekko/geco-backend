<?php

declare(strict_types=1);

namespace Geco\Support;

/**
 * Matcher minimale per espressioni cron standard a 5 campi
 * ("minuto ora giorno-mese mese giorno-settimana"), usato da
 * CronService::dispatchDue() per decidere se un job è "dovuto" nel minuto
 * corrente. Supporta gli stessi pattern comuni di un vero crontab:
 *
 *   *        qualsiasi valore
 *   5        valore esatto
 *   1,2,5    lista di valori
 *   asterisco/N   ogni N unità (es. ogni-15-minuti)
 *
 * Non copre range (1-5) o combinazioni lista+step — non necessari per i job
 * attuali (vedi CronService::jobRegistry()), ma facili da aggiungere qui
 * se in futuro servisse una schedulazione più sofisticata.
 */
class CronExpression
{
    public static function matches(string $expression, \DateTimeInterface $at): bool
    {
        $fields = preg_split('/\s+/', trim($expression));
        if (count($fields) !== 5) {
            return false; // espressione mancante/malformata: mai "dovuto"
        }

        [$minute, $hour, $day, $month, $weekday] = $fields;

        return self::fieldMatches($minute, (int) $at->format('i'))
            && self::fieldMatches($hour, (int) $at->format('G'))
            && self::fieldMatches($day, (int) $at->format('j'))
            && self::fieldMatches($month, (int) $at->format('n'))
            && self::fieldMatches($weekday, (int) $at->format('w')); // 0 (domenica) - 6 (sabato)
    }

    private static function fieldMatches(string $field, int $value): bool
    {
        if ($field === '*') {
            return true;
        }

        if (str_starts_with($field, '*/')) {
            $step = (int) substr($field, 2);
            return $step > 0 && $value % $step === 0;
        }

        if (str_contains($field, ',')) {
            foreach (explode(',', $field) as $option) {
                if ((int) trim($option) === $value) {
                    return true;
                }
            }
            return false;
        }

        return ctype_digit($field) && (int) $field === $value;
    }
}
