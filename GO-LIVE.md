🇬🇧 English · [🇮🇹 Italiano](GO-LIVE.it.md)

# Go-live checklist

To be ticked off once, before opening GECO to real users. The items are in
order: secrets first, then infrastructure, then tests. For technical details see
`INSTALL.md` (installation) and `SECURITY-AUDIT.md` (audit results).

## 1. Secrets (always do this, even if "nothing happened")

The archive received for the audit contained a real `.env`, `var/log/app.log` and
`data/upload/`: consider those secrets exposed.

- [ ] New, random and long `JWT_SECRET` (`php -r 'echo bin2hex(random_bytes(32));'`). Changing it closes all sessions.
- [ ] Database user password changed, and `DB_PASSWORD` updated in `.env`
- [ ] SMTP password changed (`MAIL_PASSWORD`) if it was the one in the archive
- [ ] `.env` never committed to GitHub (it is already in `.gitignore`: verify with `git ls-files | grep .env`)
- [ ] Old `var/log/app.log` deleted from the server (it contains usernames, emails, paths)
- [ ] No demo users (`admin-demo`, `u-demo-*`) and no fake data in the production database; `bin/seed-fake-data.php` not present on the server

## 2. Application configuration (`.env`)

- [ ] `APP_ENV=production`
- [ ] `APP_URL` and `CORS_ORIGINS` = the real https address of the frontend (only that)
- [ ] `MAX_FAILED_ATTEMPTS`, `LOCKOUT_MINUTES`, `RATE_LIMIT_LOGIN_PER_IP`: default values are fine (5 / 15 / 20)
- [ ] `CLIENT_IP_HEADER`: **empty** if the backend is directly exposed; `CF-Connecting-IP` if it sits behind a Cloudflare Tunnel **and** is not reachable any other way. Getting it wrong = all users share the same IP (and the limit triggers for everyone) or the limit can be bypassed
- [ ] `AUDIT_RETENTION_DAYS` (default 365): how long to keep the action log
- [ ] SMTP configured and tested with a real password recovery
- [ ] System cron active and the jobs visible in the **Cron** panel

## 3. Database

- [ ] Fresh install: `sql/00-fresh-install.sql`. Existing install: `sql/upgrade-2026_09-pulizia.sql`, `sql/upgrade-2026_12-sicurezza.sql` and `sql/upgrade-2026_12-i18n.sql` executed (safe to re-run; it closes active sessions, everyone logs in again once)
- [ ] Application user with privileges only on the `geco` schema (SELECT/INSERT/UPDATE/DELETE; no DROP/ALTER/FILE/SUPER)
- [ ] Database not reachable from the Internet (port 3306 not exposed)
- [ ] Automatic backup of the database **and** `data/upload`, and a **restore test** done at least once

## 4. Server and network

- [ ] Valid HTTPS on frontend and backend; HTTP→HTTPS redirect active
- [ ] Backend document root = `public/`; frontend document root = the frontend folder (nothing else)
- [ ] From outside the network, these addresses respond 403/404: `/.env`, `/vendor/composer.json`, `/var/log/`, `/data/`, `/composer.json`, `/sql/`
- [ ] Permissions: `.env` 600; `var/` and `data/upload/` writable only by the web user (not 777)
- [ ] `composer install --no-dev --optimize-autoloader` executed (no development dependencies)
- [ ] PHP: `display_errors=Off`, `upload_max_filesize` and `post_max_size` consistent with `MAX_UPLOAD_MB`
- [ ] Optional but recommended with Cloudflare: rate limiting rule on `/api/auth/*` as a second layer

## 5. GitHub

- [ ] `main` branch protected (with "Require review from Code Owners" if more than one person works on it)
- [ ] Secret scanning and Dependabot alerts enabled in the repo settings
- [ ] Latest CI run (Actions) green, including `composer audit`

## 6. Final tests, from the browser

With two test companies and one user per role (Admin, HR, User):

- [ ] An Admin of company A **sees nothing** of company B (users, customers, projects, invoices, files)
- [ ] A user with a basic role sees no menu items or restricted data (HR, invoices, users)
- [ ] Password recovery: the email arrives, the link works only once, the old password is no longer valid
- [ ] 5 wrong passwords → account locked for 15 minutes (clear message), then accessible again
- [ ] Upload of a PDF and an image works; a `.php` or `.exe` is rejected; download works
- [ ] Invoice: creation, PDF and XML are generated
- [ ] The action log (`GET /api/audit-log`, as Admin) shows the logins and changes just made
- [ ] A cron job launched manually from the panel succeeds

## 7. After launch

- [ ] First day: check `var/log/app-YYYY-MM-DD.log` for unexpected errors
- [ ] Every week for the first month: scan the action log for repeated failed logins, unusual `status` 403, unexpected exports or deletions
- [ ] Update the libraries when Dependabot proposes a security update
- [ ] Every 6–12 months: rotate `JWT_SECRET`/passwords and repeat the backup restore test

## Log of sensitive actions

What is recorded in `audit_log`: successful and failed logins, logout, request and
completion of password reset; creation/modification/deletion of users (with
the assigned role), companies, employees, invoices; deletion of projects, tasks,
tickets, customers, quotes, schedules; file upload and deletion;
bulk export/import; changes to cron jobs. For each entry: who, when, IP,
action, resource and **outcome** (including attempts denied with 403).
Passwords, tokens or the content of modified fields are never recorded
(only the field names, plus the role/status value). Usernames typed in
failed logins are recorded only if they actually exist.

Viewing: `GET /api/audit-log` (Admin: their own company; SuperAdmin: all)
with filters `usr_id`, `action` (prefix, e.g. `auth.`), `from`, `to`, `company_id`
(SuperAdmin only), `limit`, `offset`. Or directly from the database:

```sql
SELECT tms, usr_id, action, target, status, ip FROM audit_log ORDER BY id DESC LIMIT 50;
```
