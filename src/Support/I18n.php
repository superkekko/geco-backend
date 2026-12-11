<?php

declare(strict_types=1);

namespace Geco\Support;

/**
 * Traduzione dei testi in uscita (errori API, notifiche, email, etichette dei grafici).
 *
 * Il codice sorgente resta scritto in italiano (lingua di riferimento): il catalogo
 * `resources/lang/en.php` mappa il testo italiano sull'equivalente inglese. Un testo
 * senza voce in catalogo viene restituito invariato, quindi aggiungere una lingua o
 * un messaggio non può mai rompere nulla.
 *
 * Il catalogo ha due sezioni:
 *  - 'exact':     testo identico → traduzione;
 *  - 'templates': testi con segnaposto {nome} che combaciano con qualunque valore
 *                 (anche se nel codice la stringa è già interpolata da PHP).
 *
 * Lingua corrente: statica per richiesta (LocaleMiddleware / JwtMiddleware); per i job
 * cron (digest email) si usa I18n::using($lang, fn) con la lingua del destinatario.
 */
final class I18n
{
    public const SUPPORTED = ['it', 'en'];
    public const DEFAULT   = 'it';

    private static string $locale = self::DEFAULT;

    /** @var array<string, array{exact: array<string,string>, templates: array<int, array{0:string,1:string}>}> */
    private static array $catalogs = [];

    /** @var array<string, array<string, string>> cache dei risultati dei template per lingua */
    private static array $compiled = [];

    public static function locale(): string
    {
        return self::$locale;
    }

    public static function normalize(?string $lang): string
    {
        $lang = strtolower(substr(trim((string) $lang), 0, 2));
        return in_array($lang, self::SUPPORTED, true) ? $lang : self::DEFAULT;
    }

    public static function setLocale(?string $lang): void
    {
        self::$locale = self::normalize($lang);
    }

    /**
     * Prima lingua supportata di un header Accept-Language ("en-US,en;q=0.9,it;q=0.8").
     * Ritorna null se l'header è vuoto o non contiene lingue supportate.
     */
    public static function fromAcceptLanguage(string $header): ?string
    {
        foreach (explode(',', $header) as $part) {
            $code = strtolower(substr(trim(explode(';', $part)[0]), 0, 2));
            if (in_array($code, self::SUPPORTED, true)) {
                return $code;
            }
        }
        return null;
    }

    /** Esegue $fn con la lingua indicata e ripristina quella precedente (anche se $fn lancia). */
    public static function using(?string $lang, callable $fn): mixed
    {
        $previous = self::$locale;
        self::setLocale($lang);
        try {
            return $fn();
        } finally {
            self::$locale = $previous;
        }
    }

    /**
     * Traduce un testo sorgente (italiano). Con $vars sostituisce i segnaposto {nome}
     * *dopo* la traduzione, così la chiave di catalogo resta stabile.
     *
     * @param array<string, scalar|null> $vars
     */
    public static function t(string $text, array $vars = []): string
    {
        $out = self::translate($text);
        foreach ($vars as $k => $v) {
            $out = str_replace('{' . $k . '}', (string) $v, $out);
        }
        return $out;
    }

    /** Traduce un testo già interpolato (esatto, poi template). Nessuna voce → invariato. */
    public static function translate(string $text, ?string $lang = null): string
    {
        $lang = $lang === null ? self::$locale : self::normalize($lang);
        if ($lang === self::DEFAULT || $text === '') {
            return $text;
        }

        $cat = self::catalog($lang);
        if (isset($cat['exact'][$text])) {
            return $cat['exact'][$text];
        }

        $cacheKey = $lang;
        if (isset(self::$compiled[$cacheKey][$text])) {
            return self::$compiled[$cacheKey][$text];
        }
        foreach ($cat['templates'] as [$regex, $replacement]) {
            if (preg_match($regex, $text, $m)) {
                $out = $replacement;
                foreach ($m as $name => $value) {
                    if (is_string($name)) {
                        $out = str_replace('{' . $name . '}', $value, $out);
                    }
                }
                return self::$compiled[$cacheKey][$text] = $out;
            }
        }
        return $text;
    }

    /** Chiavi JSON i cui valori (stringhe, o array di stringhe) vanno tradotti in uscita. */
    private const TRANSLATED_KEYS = ['error', 'message', 'validation', 'errors', 'warnings', 'ultimo_esito', 'summary'];

    /**
     * Traduce ricorsivamente i testi "per l'utente" di una risposta JSON, senza toccare
     * i dati (nomi, descrizioni inserite dagli utenti): solo i valori sotto TRANSLATED_KEYS.
     */
    public static function translatePayload(mixed $data, bool $inside = false): mixed
    {
        if (self::$locale === self::DEFAULT) {
            return $data;
        }
        if (is_string($data)) {
            return $inside ? self::translate($data) : $data;
        }
        if (!is_array($data)) {
            return $data;
        }
        foreach ($data as $key => $value) {
            $isMessageKey = is_string($key) && in_array($key, self::TRANSLATED_KEYS, true);
            if ($isMessageKey || $inside) {
                $data[$key] = self::translatePayload($value, true);
            } elseif (is_array($value)) {
                $data[$key] = self::translatePayload($value, false);
            }
        }
        return $data;
    }

    // ---------------------------------------------------------------

    /** @return array{exact: array<string,string>, templates: array<int, array{0:string,1:string}>} */
    private static function catalog(string $lang): array
    {
        if (isset(self::$catalogs[$lang])) {
            return self::$catalogs[$lang];
        }

        $file = __DIR__ . "/../../resources/lang/{$lang}.php";
        $raw  = is_file($file) ? (require $file) : [];

        $templates = [];
        foreach (($raw['templates'] ?? []) as $source => $target) {
            // "Il campo {field} è obbligatorio" → /^Il campo (?<field>.+?) è obbligatorio$/su
            $regex = '';
            $parts = preg_split('/(\{[a-z_]+\})/i', (string) $source, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $part) {
                if (preg_match('/^\{([a-z_]+)\}$/i', $part, $m)) {
                    $regex .= '(?<' . $m[1] . '>.+?)';
                } else {
                    $regex .= preg_quote($part, '/');
                }
            }
            $templates[] = ['/^' . $regex . '$/su', (string) $target];
        }

        return self::$catalogs[$lang] = ['exact' => $raw['exact'] ?? [], 'templates' => $templates];
    }
}
