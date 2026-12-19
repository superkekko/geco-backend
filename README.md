🇬🇧 English · [🇮🇹 Italiano](README.it.md)

# GECO — Backend

REST API of GECO, a multi-company ERP for projects, tasks, issues, timesheets,
clients, quotations, invoices (with FatturaPA XML and PDF), employees and
resource planning.

**Stack:** PHP 8.2+ · Slim 4 · PHP-DI · MeekroDB (MariaDB/MySQL) · JWT (HS256) · Monolog.
The frontend lives in the [geco-frontend](https://github.com/superkekko/geco-frontend) repository.

## Quick start

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env            # then fill in the values (see below)
mysql -u root -p geco < sql/00-fresh-install.sql
php bin/seed-first-superadmin.php   # (STANDALONE=1: php bin/seed-first-admin.php, see INSTALL)
```

The web server's document root must be the **`public/`** folder: everything else
(`.env`, `vendor/`, `var/`, `data/`) must never be reachable from the web.

To try it locally: `php -S localhost:8080 -t public public/index.php`.

## Configuration (`.env`)

| Variable | Notes |
|----------|-------|
| `APP_ENV` | `development` or `production`. In production errors are not displayed and the DI container is compiled |
| `APP_URL` | Public URL **of the frontend** (https, no trailing slash): used for the links in emails |
| `DB_HOST` `DB_PORT` `DB_NAME` `DB_USER` `DB_PASSWORD` | Database connection |
| `AUTO_MIGRATE` | `1` (default): database migrations run automatically on the first request after an update; `0`: only with `php bin/migrate.php` |
| `JWT_SECRET` | At least 32 random characters (`openssl rand -hex 32`); in production the app refuses to start with a weak value |
| `JWT_EXPIRY_HOURS` `JWT_REFRESH_DAYS` | Lifetime of access and refresh tokens |
| `CORS_ORIGINS` | Allowed frontend origins, comma-separated |
| `MAX_FAILED_ATTEMPTS` / `LOCKOUT_MINUTES` | Consecutive wrong passwords before the account is temporarily locked (default 5 / 15 minutes) |
| `RATE_LIMIT_LOGIN_PER_IP` / `RATE_LIMIT_WINDOW_MINUTES` | Maximum failed logins per IP within the window (default 20 / 15 minutes) |
| `AUDIT_RETENTION_DAYS` | Days to keep the `audit_log` action log (default 365) |
| `CLIENT_IP_HEADER` | Only behind a trusted proxy (e.g. `CF-Connecting-IP`); empty = connection IP |
| `UPLOAD_PATH` `MAX_UPLOAD_MB` | Folder and maximum size of attachments |
| `MAIL_*` | SMTP for first login, password reset and notifications |
| `SAAS_PROVIDER_*` | Tax data of the platform operator, for subscription invoices |

The `.env` file contains secrets: it must never be committed or included in packages.

## Scheduled jobs

A single entry in the system cron; individual jobs are managed from the SuperAdmin «Cron» panel:

```
* * * * * php /path/to/geco-backend/bin/cron-master.php
```

## Structure

```
public/     index.php and .htaccess (the only exposed folder)
config/     dependencies.php (DI and settings), middleware.php, routes.php
src/        Controllers, Services, Middleware
bin/        cron-master, seed-first-superadmin, seed-first-admin, send-notifications, ...
sql/        clean install schema
resources/  email templates (it + en/) and translation catalog (lang/en.php)
vendor-extra/  dompdf, fatturapa, fakerphp (libraries not managed by Composer)
```

## Tests

The security tests (isolation between companies, privileges, sessions, password reset, uploads) are
end-to-end: they start the backend on a **test** database and query it over HTTP.

```bash
# .env with APP_ENV=development and a test DB with the schema already loaded
GECO_TEST_DB_OK=1 MYSQL_CMD="mysql -uroot -p… geco" tests/security/run.sh
```

Warning: the script deletes and regenerates the data of the configured DB. The same tests run
on GitHub Actions (`.github/workflows/ci.yml`) together with PHP lint and `composer audit`.

## Documentation

- [`GO-LIVE.md`](GO-LIVE.md) — checklist to tick off before opening the app to real users, plus the log of sensitive actions
- [`INSTALL.md`](INSTALL.md) — full installation, production, upgrades, common problems
- [`DEVELOPMENT.md`](DEVELOPMENT.md) — architecture, authorizations, recipes for adding endpoints, permissions, jobs
- [`SECURITY-AUDIT.md`](SECURITY-AUDIT.md) — security audit outcome and pre-production checklist
- [`SEED-DATA.md`](SEED-DATA.md) — sample data (development only)

## Security

Every query filters by `company_id` and every resource goes through `AccessService`.
Before going to production follow the checklist in `SECURITY-AUDIT.md`
(secret rotation, `APP_ENV=production`, HTTPS, file permissions).

## Language and company profile

Each company has a `lingua` (language, `it` or `en`) and a `valuta` (currency, `EUR` or `USD`), which can be set by an Admin or SuperAdmin:

- `it`: electronic invoicing (SDI XML + PDF), VAT number and PEC required, EUR only.
- `en`: PDF only, in English, EUR or USD currency, no SDI XML (the endpoint answers 400), VAT number/PEC optional.

Each invoice records the language and currency it was issued with (`invoice.lingua`, `invoice.valuta`):
if the company changes profile, invoices already issued stay as they were (PDF and SDI XML availability included).

The interface language, instead, is per user (`user.lang`, `it` or `en`, default `it`).

### Translation of backend messages

Texts in the code stay in Italian; `Geco\Support\I18n` translates the outgoing ones (errors, messages, notifications, emails)
using the `resources/lang/en.php` catalog. The response language is the `Accept-Language` header (sent by the frontend),
otherwise `user.lang` from the JWT, otherwise `it`. User-entered data is never translated. Details and recipes
in [`DEVELOPMENT.md`](DEVELOPMENT.md); test: `php tests/i18n/test_i18n.php` (no database needed).

## License

MIT — see [LICENSE](LICENSE). Third-party components and their licenses: [THIRD-PARTY.md](THIRD-PARTY.md).
