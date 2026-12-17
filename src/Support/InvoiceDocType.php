<?php
declare(strict_types=1);

namespace Geco\Support;

/**
 * Tipologie di documento delle fatture (invoice.tipo_doc): si salva il codice SDI
 * (come fa il frontend), il nome si ricava in visualizzazione.
 * I vecchi nomi in italiano (Fattura, Nota di credito, ...) sono accettati in
 * ingresso e convertiti nel codice (e le righe esistenti vengono convertite dalla
 * migrazione 0004).
 */
final class InvoiceDocType
{
    public const INVOICE     = 'TD01';
    public const CREDIT_NOTE = 'TD04';
    public const DEBIT_NOTE  = 'TD05';
    public const FEE_NOTE    = 'TD06';

    /** Documenti che aumentano il fatturato; gli altri (note di credito) lo riducono. */
    public const POSITIVE = [self::INVOICE, self::DEBIT_NOTE, self::FEE_NOTE];

    private const LEGACY = [
        'Fattura'         => self::INVOICE,
        'Nota di credito' => self::CREDIT_NOTE,
        'Nota debito'     => self::DEBIT_NOTE,
        'Parcella'        => self::FEE_NOTE,
    ];

    private const NAMES = [
        'it' => [self::INVOICE => 'Fattura', self::CREDIT_NOTE => 'Nota di credito', self::DEBIT_NOTE => 'Nota debito', self::FEE_NOTE => 'Parcella'],
        'en' => [self::INVOICE => 'Invoice', self::CREDIT_NOTE => 'Credit note', self::DEBIT_NOTE => 'Debit note', self::FEE_NOTE => 'Fee note'],
    ];

    /** Codice SDI da un valore in ingresso (codice o vecchio nome italiano). */
    public static function code(string $value): string
    {
        return self::LEGACY[$value] ?? $value;
    }

    public static function isPositive(string $value): bool
    {
        return in_array(self::code($value), self::POSITIVE, true);
    }

    /** Nome del documento nella lingua indicata (it/en); se sconosciuto il valore stesso. */
    public static function name(string $value, string $lang): string
    {
        $code = self::code($value);
        return self::NAMES[$lang === 'en' ? 'en' : 'it'][$code] ?? $value;
    }
}
