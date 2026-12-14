[🇬🇧 English](THIRD-PARTY.md) · 🇮🇹 Italiano

# Software di terze parti

Il codice di GECO è rilasciato con [licenza MIT](LICENSE). Questo file elenca i
componenti di terze parti inclusi nel backend, con le rispettive licenze. Ogni
componente mantiene la propria licenza (i testi sono inclusi accanto al codice).

## Inclusi in `vendor-extra/` (senza Composer)

| Componente | Versione | Licenza | Note |
|---|---|---|---|
| [dompdf/dompdf](https://github.com/dompdf/dompdf) | 1.2.1 | LGPL-2.1 | Generazione PDF. Incluso senza modifiche; licenza in `vendor-extra/dompdf/LICENSE.LGPL` |
| ↳ [php-font-lib](https://github.com/dompdf/php-font-lib) | incluso | LGPL (testo 2.1 allegato; `composer.json` indica LGPL-3.0) | Lettura font |
| ↳ [php-svg-lib](https://github.com/dompdf/php-svg-lib) | incluso | LGPL-3.0 (intestazioni dei sorgenti e `composer.json`; il file `LICENSE` distribuito dal progetto contiene il testo GPL-3.0) | Rendering SVG |
| ↳ [php-css-parser](https://github.com/sabberworm/PHP-CSS-Parser) | incluso | MIT | © 2011 Raphael Schweikert |
| ↳ html5lib (parser HTML5), Cpdf, font | inclusi | Vedi `vendor-extra/dompdf/README.md` e le intestazioni dei file | I font includono DejaVu (licenza libera Bitstream Vera/DejaVu) e le metriche dei font base Adobe (AFM) |
| [s2software/fatturapa](https://github.com/s2software/fatturapa) | — | MIT | © 2019 S2 Software di Storti Stefano. XML della fattura elettronica (FatturaPA) |
| [FakerPHP/Faker](https://github.com/FakerPHP/Faker) (+ `composer`, `psr/container`, `symfony/deprecation-contracts`) | incluso | MIT | Usato solo da `bin/seed-fake-data.php` (dati demo). **Modificato**: le callable stringa `'static::metodo'` sono state sostituite con `[static::class, 'metodo']` (deprecazione PHP 8.2) in `Base.php`, `en_CA/Address.php`, `pt_BR/PhoneNumber.php` |

## Installati con Composer (`composer.lock`)

| Pacchetto | Licenza |
|---|---|
| slim/slim, slim/psr7, php-di/php-di, php-di/invoker, laravel/serializable-closure, monolog/monolog, psr/*, fig/http-message-util, ralouphie/getallheaders, respect/validation, respect/stringifier, symfony/polyfill-mbstring | MIT |
| firebase/php-jwt, nikic/fast-route | BSD-3-Clause |
| sergeytsalkov/meekrodb | LGPL-3.0 |
| Solo sviluppo (`require-dev`): phpunit/phpunit e dipendenze | BSD-3-Clause / MIT |

## Sui componenti LGPL

dompdf, php-font-lib, php-svg-lib e MeekroDB sono usati come librerie separate,
senza modifiche al loro codice, e il sorgente è incluso nel repository o scaricato
da Composer: si possono sostituire con un'altra versione in qualsiasi momento.
Le condizioni della loro licenza valgono per loro, non per il codice di GECO.
Se ridistribuisci GECO, conserva i file di licenza che accompagnano queste librerie.

Questo riepilogo ha scopo informativo e non è una consulenza legale. Per
ricontrollarlo dopo un aggiornamento delle dipendenze: `composer licenses`
(pacchetti Composer) e i file `LICENSE` in `vendor-extra/`.
