🇬🇧 English · [🇮🇹 Italiano](THIRD-PARTY.it.md)

# Third-party software

GECO's own code is released under the [MIT License](LICENSE). This file lists the
third-party components shipped with the backend, with their licenses. Each
component keeps its own license (license texts are included next to the code).

## Vendored in `vendor-extra/` (no Composer needed)

| Component | Version | License | Notes |
|---|---|---|---|
| [dompdf/dompdf](https://github.com/dompdf/dompdf) | 1.2.1 | LGPL-2.1 | PDF generation. Included unmodified; license in `vendor-extra/dompdf/LICENSE.LGPL` |
| ↳ [php-font-lib](https://github.com/dompdf/php-font-lib) | bundled | LGPL (2.1 text shipped; `composer.json` says LGPL-3.0) | Font reading |
| ↳ [php-svg-lib](https://github.com/dompdf/php-svg-lib) | bundled | LGPL-3.0 (source headers and `composer.json`; the `LICENSE` file shipped upstream contains the GPL-3.0 text) | SVG rendering |
| ↳ [php-css-parser](https://github.com/sabberworm/PHP-CSS-Parser) | bundled | MIT | © 2011 Raphael Schweikert |
| ↳ html5lib (HTML5 parser), Cpdf, fonts | bundled | See `vendor-extra/dompdf/README.md` and file headers | Fonts include DejaVu (free Bitstream Vera/DejaVu license) and Adobe core-font metrics (AFM) |
| [s2software/fatturapa](https://github.com/s2software/fatturapa) | — | MIT | © 2019 S2 Software di Storti Stefano. Italian e-invoice (FatturaPA) XML |
| [FakerPHP/Faker](https://github.com/FakerPHP/Faker) (+ `composer`, `psr/container`, `symfony/deprecation-contracts`) | bundled | MIT | Used only by `bin/seed-fake-data.php` (demo data). **Modified**: `'static::method'` string callables replaced with `[static::class, 'method']` (PHP 8.2 deprecation) in `Base.php`, `en_CA/Address.php`, `pt_BR/PhoneNumber.php` |

## Installed with Composer (`composer.lock`)

| Package | License |
|---|---|
| slim/slim, slim/psr7, php-di/php-di, php-di/invoker, laravel/serializable-closure, monolog/monolog, psr/*, fig/http-message-util, ralouphie/getallheaders, respect/validation, respect/stringifier, symfony/polyfill-mbstring | MIT |
| firebase/php-jwt, nikic/fast-route | BSD-3-Clause |
| sergeytsalkov/meekrodb | LGPL-3.0 |
| Development only (`require-dev`): phpunit/phpunit and its dependencies | BSD-3-Clause / MIT |

## About the LGPL components

dompdf, php-font-lib, php-svg-lib and MeekroDB are used as separate libraries,
without changes to their code, and their source is included in this repository
or fetched by Composer, so they can be replaced by another version at any time.
Their license terms apply to them, not to GECO's own code. If you redistribute
GECO, keep the license files that accompany these libraries.

This summary is informational and is not legal advice. To check it again after
updating dependencies: `composer licenses` (for the Composer packages) and the
`LICENSE` files in `vendor-extra/`.
