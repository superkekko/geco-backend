[🇬🇧 English](README.md) · 🇮🇹 Italiano

# GECO — Backend

API REST di GECO, gestionale multi-company per progetti, task, issue, timesheet,
clienti, preventivi, fatture (con XML FatturaPA e PDF), dipendenti e
pianificazione risorse.

**Stack:** PHP 8.2+ · Slim 4 · PHP-DI · MeekroDB (MariaDB/MySQL) · JWT (HS256) · Monolog.
Il frontend è nel repository [geco-frontend](https://github.com/superkekko/geco-frontend).

## Avvio rapido

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env            # poi compila i valori (vedi sotto)
mysql -u root -p geco < sql/00-fresh-install.sql
php bin/seed-first-superadmin.php   # (STANDALONE=1: php bin/seed-first-admin.php, vedi INSTALL)
```

Il document root del web server deve essere la cartella **`public/`**: tutto il
resto (`.env`, `vendor/`, `var/`, `data/`) non deve mai essere raggiungibile dal web.

Per provarlo in locale: `php -S localhost:8080 -t public public/index.php`.

## Configurazione (`.env`)

| Variabile | Note |
|-----------|------|
| `APP_ENV` | `development` o `production`. In produzione gli errori non sono mostrati e il container DI è compilato |
| `APP_URL` | URL pubblico **del frontend** (https, senza slash finale): serve ai link nelle email |
| `DB_HOST` `DB_PORT` `DB_NAME` `DB_USER` `DB_PASSWORD` | Connessione al database |
| `AUTO_MIGRATE` | `1` (default): le migrazioni del database partono da sole al primo accesso dopo un aggiornamento; `0`: solo a mano con `php bin/migrate.php` |
| `JWT_SECRET` | Almeno 32 caratteri casuali (`openssl rand -hex 32`); in produzione l'app non parte con un valore debole |
| `JWT_EXPIRY_HOURS` `JWT_REFRESH_DAYS` | Durata access e refresh token |
| `CORS_ORIGINS` | Origini del frontend ammesse, separate da virgola |
| `MAX_FAILED_ATTEMPTS` / `LOCKOUT_MINUTES` | Password errate consecutive prima del blocco temporaneo dell'account (default 5 / 15 minuti) |
| `RATE_LIMIT_LOGIN_PER_IP` / `RATE_LIMIT_WINDOW_MINUTES` | Login falliti massimi per IP nella finestra (default 20 / 15 minuti) |
| `AUDIT_RETENTION_DAYS` | Giorni di conservazione del registro azioni `audit_log` (default 365) |
| `CLIENT_IP_HEADER` | Solo dietro proxy fidato (es. `CF-Connecting-IP`); vuoto = IP della connessione |
| `UPLOAD_PATH` `MAX_UPLOAD_MB` | Cartella e dimensione massima degli allegati |
| `MAIL_*` | SMTP per primo accesso, reset password e notifiche |
| `SAAS_PROVIDER_*` | Dati fiscali del gestore, per le fatture di abbonamento |

Il file `.env` contiene segreti: non va mai committato né incluso nei pacchetti.

## Job pianificati

Una sola voce nel cron di sistema; i singoli job si gestiscono dal pannello SuperAdmin «Cron»:

```
* * * * * php /percorso/a/geco-backend/bin/cron-master.php
```

## Struttura

```
public/     index.php e .htaccess (unica cartella esposta)
config/     dependencies.php (DI e settings), middleware.php, routes.php
src/        Controllers, Services, Middleware
bin/        cron-master, seed-first-superadmin, seed-first-admin, send-notifications, ...
sql/        schema di installazione pulita
resources/  template delle email (it + en/) e catalogo di traduzione (lang/en.php)
vendor-extra/  dompdf, fatturapa, fakerphp (librerie non gestite da Composer)
```

## Test

I test di sicurezza (isolamento tra company, privilegi, sessioni, reset password, upload) sono
end-to-end: avviano il backend su un database **di prova** e lo interrogano via HTTP.

```bash
# .env con APP_ENV=development e DB di prova con lo schema già caricato
GECO_TEST_DB_OK=1 MYSQL_CMD="mysql -uroot -p… geco" tests/security/run.sh
```

Attenzione: lo script cancella e rigenera i dati del DB configurato. Gli stessi test girano
su GitHub Actions (`.github/workflows/ci.yml`) insieme a lint PHP e `composer audit`.

## Documentazione

- [`GO-LIVE.it.md`](GO-LIVE.it.md) — checklist da spuntare prima di aprire l'app agli utenti reali, più il registro delle azioni sensibili
- [`INSTALL.it.md`](INSTALL.it.md) — installazione completa, produzione, aggiornamenti, problemi frequenti
- [`DEVELOPMENT.it.md`](DEVELOPMENT.it.md) — architettura, autorizzazioni, ricette per aggiungere endpoint, permessi, job
- [`SECURITY-AUDIT.it.md`](SECURITY-AUDIT.it.md) — esito dell'audit di sicurezza e checklist pre-produzione
- [`SEED-DATA.it.md`](SEED-DATA.it.md) — dati di prova (solo sviluppo)

## Sicurezza

Ogni query filtra per `company_id` e ogni risorsa passa da `AccessService`.
Prima di andare in produzione segui la checklist in `SECURITY-AUDIT.it.md`
(rotazione dei segreti, `APP_ENV=production`, HTTPS, permessi dei file).

## Lingua e profilo della company

Ogni company ha una `lingua` (`it` o `en`) e una `valuta` (`EUR` o `USD`), impostabili da Admin o SuperAdmin:

- `it`: fatturazione elettronica (XML SDI + PDF), P.IVA e PEC obbligatorie, solo EUR.
- `en`: solo PDF in inglese, valuta EUR o USD, nessun XML SDI (l'endpoint risponde 400), P.IVA/PEC facoltative.

Ogni fattura registra la lingua e la valuta con cui è stata emessa (`invoice.lingua`, `invoice.valuta`):
se la company cambia profilo, le fatture già emesse restano com'erano (PDF e disponibilità dell'XML SDI compresi).

La lingua dell'interfaccia è invece per utente (`user.lang`, `it` o `en`, default `it`).

### Traduzione dei messaggi del backend

I testi nel codice restano in italiano; `Geco\Support\I18n` traduce quelli in uscita (errori, messaggi, notifiche, email)
con il catalogo `resources/lang/en.php`. La lingua della risposta è l'header `Accept-Language` (lo invia il frontend),
altrimenti `user.lang` del JWT, altrimenti `it`. I dati inseriti dagli utenti non vengono mai tradotti. Dettagli e ricette
in [`DEVELOPMENT.it.md`](DEVELOPMENT.it.md); test: `php tests/i18n/test_i18n.php` (senza database).

## Licenza

MIT — vedi [LICENSE](LICENSE). Componenti di terze parti e relative licenze: [THIRD-PARTY.it.md](THIRD-PARTY.it.md).
