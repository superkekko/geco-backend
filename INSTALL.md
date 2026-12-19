🇬🇧 English · [🇮🇹 Italiano](INSTALL.it.md)

# GECO — Installation guide

How to install GECO from scratch (production server or test environment) and
how to secure it. To work on the code see
[`DEVELOPMENT.md`](DEVELOPMENT.md); for using the application see
[`USER-GUIDE.md`](https://github.com/superkekko/geco-frontend/blob/main/USER-GUIDE.md) in the frontend repository.

GECO consists of two independent parts:

| Part | Folder | Technology | Build |
|------|--------|------------|-------|
| Backend (REST API) | `geco-be` | PHP 8.2+, Slim 4, MySQL/MariaDB | `composer install` |
| Frontend | `geco-fe` | Vue 3 + Tailwind via CDN, static files | none |

## 1. Requirements

**Backend server**

- PHP **8.2 or higher** with the `pdo_mysql`, `mbstring`, `zip` and `gd` extensions
  (`gd` is needed for cropping avatars).
- `allow_url_fopen` enabled and outbound access to `date.nager.at`: the
  holiday calendar, used by timesheets, is downloaded from there and
  then cached for 30 days.
- MySQL 8 or MariaDB 10.5+.
- [Composer](https://getcomposer.org/) to install dependencies.
- Apache with `mod_rewrite` (the `public/.htaccess` file is already provided). With
  Nginx you need the equivalent: forward everything that is not a file to
  `public/index.php`.

**Frontend server**

- Any static web server. No Node, no build.
- Users' browsers must be able to reach `cdn.tailwindcss.com`,
  `fonts.googleapis.com` and `unpkg.com` (from which `index.html` loads Vue and Vue Router): without
  Internet on the user side the interface does not load.

**Email (recommended)**: an SMTP account. Without it the app works but cannot
send first-login links, password recovery and the notification digest.

## 2. Database

```sql
CREATE DATABASE geco CHARACTER SET utf8mb4;
CREATE USER 'geco'@'%' IDENTIFIED BY '<strong password>';
GRANT ALL ON geco.* TO 'geco'@'%';
FLUSH PRIVILEGES;
```

Load the schema: **a single file**, containing all the tables and the
registration of the 5 cron jobs.

```
mysql -u geco -p geco < geco-be/sql/00-fresh-install.sql
```

There is no migration system: see `DEVELOPMENT.md` for how to handle
future schema changes.

## 3. Backend

```
cd geco-be
composer install --no-dev --optimize-autoloader
cp .env.example .env
mkdir -p data/upload var/log var/cache
```

The `data/upload` (attachments) and `var/` (logs and cache) folders must be
**writable by the user PHP runs as** (e.g. `www-data`).

The web server's **document root** must point to `geco-be/public`, not to the
project root: this way `.env`, `src`, `sql` and `data` are not reachable
via the web.

### `.env` file variables

| Variable | Meaning |
|----------|---------|
| `APP_ENV` | `development` for testing, **`production` in production**. In production PHP errors are not shown on screen and the container is compiled into `var/cache`. |
| `APP_URL` | Public URL of the **frontend**, without trailing slash (e.g. `https://geco.mydomain.com`). It is used to build the links in emails (`<APP_URL>/#/recupera-password/<token>`): if it is wrong, the links users receive do not work. |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Credentials created in step 2. |
| `JWT_SECRET` | Long random string: `openssl rand -hex 32`. **Never reuse** the one in the example. Changing it logs out all users. |
| `JWT_EXPIRY_HOURS` / `JWT_REFRESH_DAYS` | Lifetime of the access token (default 8 hours) and of the refresh token (default 7 days). |
| `CORS_ORIGINS` | Frontend URL, exactly as the browser writes it (scheme + host + port). Multiple values separated by commas. |
| `MAX_FAILED_ATTEMPTS` / `LOCKOUT_MINUTES` | Consecutive wrong passwords after which the account is locked for `LOCKOUT_MINUTES` minutes (default 5 / 15). The lock expires on its own. |
| `RATE_LIMIT_LOGIN_PER_IP` / `RATE_LIMIT_WINDOW_MINUTES` | Maximum failed logins per IP within the window (default 20 / 15 min); beyond that: 429 response. |
| `CLIENT_IP_HEADER` | Leave it empty if the backend is exposed directly. If it sits behind a trusted proxy/tunnel (e.g. `CF-Connecting-IP`) set it, otherwise all users share the same IP and the limit triggers for everyone. |
| `UPLOAD_PATH` / `MAX_UPLOAD_MB` | Folder and limit for attachments. If `UPLOAD_PATH` is empty it uses `data/upload` (in general, a variable left empty in `.env` falls back to its default). |
| `MAIL_*` | SMTP for emails. With `MAIL_HOST` empty, sending is skipped and logged as a warning, without making requests fail. |
| `SAAS_PROVIDER_*` | Tax data of whoever runs the platform: they appear as the issuer on the subscription invoices generated for tenants. Fill them in before creating the first company. |

Note: `DB_ROOT_PASSWORD` in `.env.example` is only for a possible Docker
environment and is not read by the application.

**`.env` format.** One `KEY=value` per line; passwords and secrets may contain any
character (`=`, `|`, `!`, `$`, `#`...). A comment starts with a space followed by `#`
(`DB_HOST=localhost  # note`). If a value contains ` #` (space + hash) or starts with
a quote, wrap it in quotes: `MAIL_PASSWORD="my # pass"` (inside double quotes `\"` and
`\\` are escapes; single quotes are literal). Values are always read as text.

## 4. First SuperAdmin

The first user cannot be created from the interface: it is seeded from the
command line, only once.

```
php bin/seed-first-superadmin.php <usr_id> "<name>" <email>
```

If SMTP is configured, an email arrives with the link to choose the password;
otherwise the link is **printed to the terminal** (valid 24 hours). The command
is idempotent: it refuses to run again if a SuperAdmin already exists.

### 4b. Standalone installation (single company, no SuperAdmin)

For a company using GECO only for itself there is no need for a SuperAdmin or a
SaaS platform. Set `STANDALONE=1` in `.env` and, **instead of** the step above, run
(once):

```
php bin/seed-first-admin.php <usr_id> "<name>" <email> "<company name>" [--lingua=it|en] [--piva=...] [--pec=...] [--valuta=EUR|USD]
```

Italian companies (default) require VAT number and PEC. The command creates the only
company and its Admin (first-access link by email or printed to the terminal).

In standalone mode the Admin edits the company registry, language/currency and uses the
**Cron** panel; creating other companies, subscription invoices and seat limits are
disabled.

**Switching mode.** `STANDALONE` is an installation mode, not a data one: if the database
already holds more than one company or a SuperAdmin, the application **refuses to start**
(HTTP 503, details in the server log).
- *SaaS → standalone*: not an in-place switch; export the data and reinstall.
- *Standalone → SaaS*: remove `STANDALONE` from `.env` and add the SuperAdmin with
  `php bin/seed-first-superadmin.php`.

## 5. Frontend

```
cd geco-fe
cp js/config.js.example js/config.js
```
### `config.js` file variables

| Variable | Meaning |
|----------|---------|
| `API_BASE_URL` | public URL of the API (it must end with `/api`, e.g. `https://api.mydomain.com/api`). Check that the address users open the frontend at is
   **identical** to `CORS_ORIGINS` (and to `APP_URL`) in the backend's `.env`. |

The frontend uses `#` navigation (e.g. `https://…/#/projects`): it does not
require any rewrite rule on the web server.

## 6. Cron: a single entry

All scheduling is handled by the application (SuperAdmin **Cron** panel). The
system cron needs **a single line**, every minute:

```
* * * * * php /path/to/geco-be/bin/cron-master.php
```

The user running the cron must be able to write to `var/log` and read the
`.env`. On Synology: Control Panel → System Utilities → Task Scheduler →
User-defined task → run every minute.

The jobs registered by the schema (times can be changed from the Cron panel):

| Job | What it does | Initial schedule |
|-----|--------------|------------------|
| `send-pending-mail` | Resends pending first-login/reset emails | every 5 minutes |
| `send-notifications` | Email digest of notifications | weekdays, 08:00 |
| `cleanup-orphan-files` | Removes attachments of deleted records from disk | every day, 02:30 |
| `purge-project-forecasts` | Cleans up expired project forecasts | every day, 03:00 |
| `generate-saas-invoices` | Generates subscription invoices that are due | every day, 04:00 |

After the first run, check in the Cron panel (`/#/cron`, as SuperAdmin) that the
5 jobs appear and that after the first execution the status is not `idle`.

## 7. First login and first company

1. Log in as SuperAdmin.
2. From **Company** create the first real company: its first Admin user
   (who receives the first-login email) and the first subscription invoice are
   also created.
3. The Admin sets the password from the link received and from there manages
   users, clients, projects, etc. on their own (see [`USER-GUIDE.md`](https://github.com/superkekko/geco-frontend/blob/main/USER-GUIDE.md)).

### Language

- The interface language is per user (`user.lang`, `it` or `en`, default `it`), chosen from the profile.
- Each company has a profile: `it` (electronic invoicing SDI XML + PDF, VAT number and PEC required, EUR only) or
  `en` (PDF only, EUR or USD, VAT number/PEC optional). It is set by an Admin or the SuperAdmin; invoices already issued
  keep the language and currency they were created with.
- Emails are in the recipient's language: the English templates are in `resources/mail-templates/en/`, the
  Italian ones in the folder root.

## 8. Password recovery

It works like this, and it should be kept in mind during installation:

- From the login page, **«Forgot password?»** opens a page where the
  user enters their email. So as not to reveal which emails exist,
  the app always answers the same way.
- If the email belongs to an active user, they receive a link
  (`<APP_URL>/#/recupera-password/<token>`) **valid 24 hours**. Opening it they choose
  the new password (minimum 8 characters, with uppercase, lowercase, number and
  special character).
- The same page is used by the **first login** link of new users.
- Requesting the reset closes the user's open sessions. Completing it also
  resets the failed login attempts counter.
- If sending the email fails (SMTP down), the `send-pending-mail` job retries
  until the link expires, without generating a new token.
- A **deactivated** user (for example locked after too many wrong
  attempts) cannot use password recovery: an Admin must first reactivate them
  from **Users** (*Active* field).
- Without SMTP no email is sent: in an emergency an Admin can set the
  user's password from the **Users** tab.

## 9. Production checklist

This is the short version; the full go-live checklist is in `GO-LIVE.md`.

- [ ] `APP_ENV=production`
- [ ] New, random `JWT_SECRET`
- [ ] `APP_URL` and `CORS_ORIGINS` equal to the real frontend address
- [ ] HTTPS active on frontend and backend (`public/.htaccess` contains the
      HTTP→HTTPS redirect, already prepared but commented out: uncomment it if needed)
- [ ] Backend document root = `public/`; `.env` out of the web's reach
- [ ] `bin/seed-fake-data.php` not present on the production server
- [ ] System cron active and 5 jobs visible in the Cron panel
- [ ] SMTP configured and tried with a real password recovery
- [ ] Periodic backup of the database **and** of the `data/upload` folder
- [ ] No test or debug file reachable via the web

## 10. Upgrading an existing installation

1. Back up the database and the `data/upload` folder.
2. Replace the backend files (without touching `.env`, `data/`, `var/`) and
   run `composer install --no-dev --optimize-autoloader`.
3. Database changes are applied **automatically** on the first request after the
   update (`sql/migrations/`, recorded in the `schema_migrations` table). You can
   also run them yourself with `php bin/migrate.php` (`--status` lists applied
   and pending ones), or set `AUTO_MIGRATE=0` in `.env` to disable the automatic
   run. If a migration fails, requests get a clear `503` and the details are in
   `var/log`; fix the cause and retry.
4. Replace the frontend files. Your `js/config.js` is not versioned (the repository only contains `js/config.js.example`): a git update does not overwrite it, but if you replace the folder by hand, keep it. If users still see the old version, clear the
   browser cache (Ctrl+F5).
5. If you enabled `APP_ENV=production` and changed dependencies, empty
   `var/cache`.

## 11. Development/testing only

`bin/seed-fake-data.php` generates a company with fictitious data. It **deletes existing
test data** (it always preserves SuperAdmin accounts) and refuses to
run if `APP_ENV` is not `development`. Details in `SEED-DATA.md`.

```
php bin/seed-fake-data.php --size=demo --yes             # Italian company (default, --lang=it)
php bin/seed-fake-data.php --size=demo --lang=en --yes   # English company (USD, PDF invoices only)
```

`--lang` sets the company profile (`company.lingua`) and the language of the
fictitious data. The users created get the same language (`user.lang`), and it
is the one used for the emails they receive. Each user can change it later from
their profile.

## 12. Common problems

| Symptom | Likely cause |
|---------|--------------|
| The frontend shows network / CORS errors | `CORS_ORIGINS` not identical to the frontend address (http/https, port, `www`). |
| Links in emails do not open the right page | `APP_URL` does not point to the frontend. |
| Emails are not sent | `MAIL_HOST` empty or wrong SMTP credentials: look at `var/log/app-YYYY-MM-DD.log` (one file per day, last 14 days kept). |
| «Session expired» all the time | `JWT_SECRET` changed recently, or the server clock is off. |
| Attachment upload fails | `data/upload` not writable, or file larger than `MAX_UPLOAD_MB` / PHP's `upload_max_filesize`. |
| Jobs do not run | Cron entry missing, or job disabled from the Cron panel. |
| Every request answers 404 | `mod_rewrite` not active or `AllowOverride` blocking the `.htaccess`. |
| No holidays in timesheets | The server cannot reach `date.nager.at` or `allow_url_fopen` is disabled. |
