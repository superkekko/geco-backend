<?php

declare(strict_types=1);

namespace Geco\Support;

/**
 * Lettore del file .env (al posto di parse_ini_file, che è un parser INI e
 * si rompe con i caratteri comuni nelle password: = | ! ? ( ) " # ecc.,
 * oltre a trasformare silenziosamente true/false/null/yes/no).
 *
 * Formato supportato (il solito dei file .env):
 *   CHIAVE=valore                 → il valore è preso così com'è, fino a fine riga
 *   CHIAVE=valore   # commento    → un commento inizia con " #" (spazio + cancelletto)
 *   CHIAVE="valore con # e spazi" → tra doppi apici: escape \" \\ \n \t \r supportati
 *   CHIAVE='valore letterale'     → tra apici singoli: nessun escape
 *   # riga di commento, righe vuote ed eventuale prefisso "export " ignorati
 *
 * Le variabili con valore vuoto non vengono impostate (valgono i valori predefiniti).
 * Nessuna interpolazione ($VAR) e nessuna conversione di tipo: i valori sono
 * sempre stringhe. Se una password contiene " #" (spazio + cancelletto) o
 * inizia con un apice, va scritta tra apici.
 */
final class Env
{
    /**
     * Legge il file e ne copia le variabili in $_ENV (le chiavi già presenti
     * vengono sovrascritte, come faceva il codice precedente).
     *
     * @return array<string,string> le variabili lette
     */
    public static function load(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $vars = self::parse((string) file_get_contents($path));
        foreach ($vars as $key => $value) {
            // Una variabile vuota (es. "UPLOAD_PATH=") equivale a "non impostata", così
            // `$_ENV['X'] ?? 'default'` usa il valore predefinito come descritto in .env.example.
            if ($value !== '') {
                $_ENV[$key] = $value;
            }
        }
        return $vars;
    }

    /** @return array<string,string> */
    public static function parse(string $content): array
    {
        $vars = [];
        $content = ltrim($content, "\xEF\xBB\xBF"); // BOM UTF-8

        foreach (preg_split('/\r\n|\n|\r/', $content) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = rtrim(substr($line, 0, $eq));
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $key)) {
                continue;
            }
            $vars[$key] = self::parseValue(ltrim(substr($line, $eq + 1)));
        }
        return $vars;
    }

    private static function parseValue(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $quote = $raw[0];
        if ($quote === '"' || $quote === "'") {
            // Cerca l'apice di chiusura (in "..." salta quelli preceduti da backslash)
            $len = strlen($raw);
            for ($i = 1; $i < $len; $i++) {
                if ($quote === '"' && $raw[$i] === '\\') {
                    $i++;
                    continue;
                }
                if ($raw[$i] === $quote) {
                    $inner = substr($raw, 1, $i - 1);
                    return $quote === '"'
                        ? strtr($inner, ['\\\\' => '\\', '\\"' => '"', '\\n' => "\n", '\\t' => "\t", '\\r' => "\r"])
                        : $inner;
                }
            }
            // apice non chiuso: tratta il valore come testo semplice
        }

        // Non tra apici: via il commento finale (" #...") e gli spazi
        if (preg_match('/^(.*?)\s+#.*$/', $raw, $m)) {
            $raw = $m[1];
        }
        return rtrim($raw);
    }
}
