<?php
// Test del traduttore backend (nessun database richiesto): php tests/i18n/test_i18n.php
declare(strict_types=1);

require __DIR__ . '/../../src/Support/I18n.php';

use Geco\Support\I18n;

$fail = 0;
function check(string $name, mixed $got, mixed $want): void
{
    global $fail;
    if ($got !== $want) {
        $fail++;
        echo "FAIL $name\n  atteso: " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n  ottenuto: " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

I18n::setLocale('it');
check('it invariato', I18n::translate('Cliente non trovato'), 'Cliente non trovato');
check('it payload invariato', I18n::translatePayload(['error' => 'Cliente non trovato']), ['error' => 'Cliente non trovato']);

I18n::setLocale('en');
check('exact', I18n::translate('Cliente non trovato'), 'Client not found');
check('template', I18n::translate("Il campo 'nome' è obbligatorio"), "The field 'nome' is required");
check('template lungo', I18n::translate("Il campo 'p_iva' è obbligatorio per le company in lingua italiana"), "The field 'p_iva' is required for Italian-language companies");
check('template minuti', I18n::translate('Troppe richieste. Riprova tra 7 minuti'), 'Too many requests. Try again in 7 minutes');
check('template prefisso', I18n::translate('Errore nella creazione della company: duplicato'), 'Error creating the company: duplicato');
check('file rifiutato', I18n::translate('foto.png: tipo di file non consentito'), 'foto.png: file type not allowed');
check('sconosciuto invariato', I18n::translate('Testo mai visto'), 'Testo mai visto');
check('t() con variabili', I18n::t('GECO — {n} nuovi aggiornamenti', ['n' => 3]), 'GECO — 3 new updates');
check('payload: chiavi tradotte', I18n::translatePayload([
    'error' => 'Dati non validi',
    'validation' => ['nome' => 'Il nome è obbligatorio', 'x' => ['Lo username è obbligatorio']],
    'data' => [['nome' => 'Il nome è obbligatorio']],
]), [
    'error' => 'Invalid data',
    'validation' => ['nome' => 'The name is required', 'x' => ['The username is required']],
    'data' => [['nome' => 'Il nome è obbligatorio']],   // dati utente: mai toccati
]);
check('using ripristina', I18n::using('it', fn() => I18n::translate('Cliente non trovato')) . '|' . I18n::locale(), 'Cliente non trovato|en');
check('Accept-Language', I18n::fromAcceptLanguage('fr-FR,en-US;q=0.8,it;q=0.5'), 'en');
check('Accept-Language vuoto', I18n::fromAcceptLanguage('fr,de'), null);
check('lingua non supportata → it', I18n::normalize('de'), 'it');

// Ogni voce del catalogo deve avere una traduzione non vuota e gli stessi segnaposto
$cat = require __DIR__ . '/../../resources/lang/en.php';
foreach (['exact', 'templates'] as $section) {
    foreach ($cat[$section] as $src => $dst) {
        if (trim($dst) === '') { $fail++; echo "FAIL catalogo: traduzione vuota per '$src'\n"; }
        preg_match_all('/\{[a-z_]+\}/i', $src, $a);
        preg_match_all('/\{[a-z_]+\}/i', $dst, $b);
        $x = array_unique($a[0]); $y = array_unique($b[0]); sort($x); sort($y);
        if ($x !== $y) {
            $fail++; echo "FAIL catalogo: segnaposto diversi in '$src'\n";
        }
    }
}

echo $fail === 0 ? "OK\n" : "$fail test falliti\n";
exit($fail === 0 ? 0 : 1);
