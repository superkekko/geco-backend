🇬🇧 English · [🇮🇹 Italiano](SECURITY-AUDIT.it.md)

# GECO — Pre-production security audit report

Date: 2-3 December 2026 · Scope: `geco-be` (PHP 8.2 / Slim 4 / MeekroDB) and `geco-fe` (Vue 3, no build).
Method: code review (authentication, authorization, upload, services, frontend), targeted searches for risky patterns, PHP lint of all files and an **end-to-end test suite** (`tests/security/`, 124 checks) run against the real backend with a test MariaDB and demo data, with two companies and a SuperAdmin. **It was not possible to run `composer audit`** from the working session (Packagist unreachable): it is run by the GitHub CI (see "Audit limits").

## Summary of results

The code was already in good shape on SQL injection (all queries use placeholders; the few interpolations come from internal whitelists), XSS (no `v-html`/`innerHTML` in the frontend), CORS (whitelist) and password handling (bcrypt cost 12, reset with a random 64-hex token).

The real problem was **isolation between companies**: several endpoints accepted numeric ids from the client without checking that they belonged to the user's company. They have been fixed. **Until you apply these fixes and the manual actions in the "Before go-live" section, I do not recommend going to production with multiple real companies.**

| # | Severity | Issue | Status |
|---|---------|----------|-------|
| 1 | Critical | An Admin could modify/deactivate/delete/reset the password of users of **other companies** (and of SuperAdmins) via `PUT/DELETE /api/users/{id}` | Fixed |
| 2 | Critical | An Admin could assign the `SuperAdmin` role (to themselves or others), also through user import | Fixed |
| 3 | High | `.env` with real secrets, `var/log/app.log` and `data/upload/` present in the archive received | **Manual action** |
| 4 | High | `APP_ENV=development` and `APP_URL` with the backend over `http://` (wrong, unencrypted reset links) | **Manual action** |
| 5 | High | Sub-resources by id without ownership check: notes (task, issue, client, employees, quotes), contact persons, quote activities, invoice lines, timesheet lines and expenses → cross-company or cross-user read/modify/delete | Fixed |
| 6 | High | `DELETE` of tasks, issues, clients, quotes without checking access to the resource (cross-company) | Fixed |
| 7 | Medium | `JWT_SECRET` with `change-me` fallback: with a weak secret tokens can be forged (even SuperAdmin) | Fixed (blocked in production) |
| 8 | Medium | `user.sede` (free text) ended up in the URL and cache file name of holidays (write path traversal / limited SSRF) | Fixed |
| 9 | Medium | Refresh tokens stored in plain text in the DB | Fixed (SHA-256) |
| 10 | Medium | No security headers; HTTPS redirect commented out | Headers added; HTTPS **manual action** |
| 11 | Medium | Vue/Vue Router/Tailwind from CDN with floating versions and no SRI, with session token in `localStorage` | Vue/Router now local and pinned; Tailwind pinned |
| 12 | Medium | Permanent account lock after 5 attempts: anyone who knows a username can lock it (DoS); no per-IP rate limit | Fixed (timed lock `LOCKOUT_MINUTES`, per-IP rate limit on login and forgot-password; on existing installs run `sql/upgrade-2026_12-sicurezza.sql`) |
| 13 | Low | No return in `getEmployeeIds` for non-HR roles → 500 error | Fixed |
| 14 | Low | User enumeration through login response time | Fixed |
| 15 | Low | Logs with username/email; verbose JWT message; `X-Forwarded-For` not validated | Fixed |
| 16 | Low | File name in the `Content-Disposition` header not sanitized; `nosniff` missing | Fixed |
| 17 | Bug | Dashboard: timesheet counts always 0 (literal `'year_month'`, real column `period`) | Fixed |
| 18 | Low | dompdf 1.2.1 (old) in `vendor-extra/` | Recommendation |
| 19 | High | When creating tasks, issues, projects, quotes, invoices, schedules or timesheet lines one could specify the id of a client/project/task of **another company**; the invoice copied that client's master data (data leak) | Fixed |
| 20 | Critical | **Human Resource** role: `PUT /api/employees/{id}` with `action=user` modified **any user of any company** and changed their role (even to SuperAdmin); an employee could be linked to users of other companies, and the status change activated/deactivated their account | Fixed |
| 21 | Medium | Refresh token reusable within the second following rotation (`>=` instead of `>`) | Fixed |
| 22 | Low | Malformed JWT (e.g. `abc.def.ghi`) caused a 500 instead of a 401; creating a client, issue or employee returned 500 (string id with `strict_types`) after the record had already been inserted; the seed did not assign the password to the demo admin; email recipients not validated in the SMTP mailer | Fixed |

## Details of the fixes

### 1–2. User management (`UserService`)
- `update()` and `delete()` now look up the user with `id = ? AND company_id = ?` (company of the current user). Previously the query had no company filter.
- A non-SuperAdmin user cannot manage a SuperAdmin.
- Roles validated against the known list; only a SuperAdmin can assign `SuperAdmin`. This also applies to import (which goes through `create()`).
- Changing the password or deactivating a user closes their sessions (refresh tokens).

### 5–6. Sub-resources and DELETE
- Notes, contact persons and quote activities: the methods `editNote/deleteNote/editPerson/deletePerson/editActivity/deleteActivity` now require the parent id already authorized by the controller and filter on `id = ? AND id_genitore = ?`.
- Invoice lines: query with `JOIN invoice` and the user's `company_id`.
- Timesheet: lines and expenses must belong to the authorized timesheet (`entryBelongsTo` / `expenseBelongsTo`), also for `timesh_detail_id` in the body.
- `DELETE` on tasks, issues, clients, quotes: added `canAccessResource` after the permission check.

### 7–9. Authentication
- In production `public/index.php` refuses to start (generic 500, details in the PHP log) if `JWT_SECRET` is missing, `change-me` or < 32 characters.
- Refresh tokens stored as SHA-256 (the `varchar(250)` column is enough). **Effect at deploy: active sessions are closed and users must log in again.**
- After `resetPassword` all the user's sessions are closed.
- Login: dummy `password_verify` when the user does not exist (uniform timing).
- Logs: `usr_id` is recorded instead of username/email; generic JWT message.
- IP for `login_log`: if `X-Forwarded-For` is not a valid IP, `REMOTE_ADDR` is used.

### 19–20. References and employees
- New `AccessService::referencesInCompany()`: the fields `client_id`, `id_progetto`, `id_padre`, `id_task`, `id_project`, `project` must point to records of the same company, otherwise 400 "Riferimento a un elemento non valido". Applied to tasks, issues, projects, quotes, invoices (including lines), schedules, timesheet lines. The client queries of `InvoiceService` are also filtered by company (defense in depth).
- `EmployeeService::updateLinkedUser()`: the user must be the one linked **to that employee** and of the same company; roles must be known; `SuperAdmin` can only be assigned by a SuperAdmin and `Admin` only by Admin/SuperAdmin. The `usr_id` link of an employee requires a user of the same company who is not a SuperAdmin. `changeStatus` acts only on the user of the same company.
- Behavior note: the Human Resource role can no longer assign `Admin`. If needed, it must be granted explicitly.

### 8, 13, 16, 17. Other backend
- `HolidayService`: `sede` reduced to a 2-letter country code (`"Trento (IT)"` → `IT`, otherwise `IT`); empty results caused by network errors are no longer cached for 30 days. Useful side effect: previously `"Trento (IT)"` never produced any holidays.
- `AccessService::getEmployeeIds` returns `[]` for roles without access.
- `AuthService`: the rotated refresh token is no longer reusable (`token_expire > NOW()`); `JwtMiddleware` responds 401 also for tokens with an undecodable payload; `addEvent` always receives an `int`; `SmtpMailer` discards invalid recipients (no SMTP command injection); `bin/seed-fake-data.php` assigns the password to the demo admin.
- `FileController::download`: sanitized file name, UTF-8 `filename*`, `X-Content-Type-Options: nosniff`.
- `DashboardService`: `period = ?` and `LEFT(t.period, 4) = ?` instead of `'year_month'` / `YEAR('year_month')`.

### 10–11. Headers and frontend
- `geco-be/public/.htaccess`: nosniff, X-Frame-Options, Referrer-Policy, Permissions-Policy, `Cache-Control: no-store`, CSP `default-src 'none'`, HSTS (only if the request is HTTPS), `Options -Indexes`, hidden files denied. HTTPS redirect left commented out with the note about the reverse proxy.
- `geco-fe/.htaccess` (new): nosniff, Referrer-Policy, Permissions-Policy, `frame-ancestors 'none'`, HSTS.
- `geco-fe/index.html`: Vue 3.5.46 and Vue Router 4.6.4 served from `js/vendor/` (with licenses), local importmap; Tailwind pinned to 3.4.17.
- `.gitignore`: now also ignores `data/upload/*`.

## Before go-live (manual actions — not fixable from code)

1. **Rotate immediately** `JWT_SECRET` (`openssl rand -hex 32`) and the DB password: the real `.env` travelled in an archive. Also change any SMTP password. After rotating the JWT secret all sessions expire (expected).
2. Set `APP_ENV=production` (hides errors and enables the Warning log level).
3. Set `APP_URL` to the **https URL of the frontend** (not the backend) and configure `MAIL_*`: today without SMTP nobody receives the reset link.
4. Web Station DocumentRoot = `geco-be/public` and `geco-fe`. Verify from outside that `https://…/.env`, `…/vendor/composer.json`, `…/var/log/app.log`, `…/data/` respond 403/404.
5. Never include `.env`, `var/`, `data/upload/` in packages. Delete the existing `var/log/app.log`: it contains usernames, emails and paths.
6. HTTPS everywhere (Cloudflare Tunnel or Synology certificate); then enable the redirect in `.htaccess` (`X-Forwarded-Proto` variant if behind a proxy). If some header does not appear, enable `mod_headers` in Web Station.
7. File permissions: `.env` 600 (readable only by the web user), `var/` and `data/upload/` writable only by the web user (not 777: today `data/` and `data/upload/` are 777 in the archive).
8. `CORS_ORIGINS` only with the https origin of the frontend (already the case).
9. Database: application user with DML-only privileges on the `geco` schema (no `DROP/ALTER/FILE`), not reachable from the Internet. Automatic backups and restore test.
10. `user_session` table: no migration needed; old rows (plain-text tokens) no longer match and expire on their own.
11. After deploy: test with two test companies that an Admin of one cannot see/modify anything of the other (users, tasks, notes, timesheets, files).

## Recommendations (not applied)

- **Rate limiting and account lock — resolved.** Timed lock (`user.locked_until`), 20 failed logins/IP in 15 min → 429, forgot-password 5/IP and 3/email/hour. Note: behind a proxy/tunnel set `CLIENT_IP_HEADER`, otherwise the IP seen is always that of the proxy.
- **8 h access token** with roles in the payload: a deactivated or demoted user keeps the old privileges until expiry. Consider 15–60 minutes (refresh already exists) or a `valid` check on every request.
- **Token in `localStorage`**: readable by any XSS. Today I found no XSS sinks, but the risk remains tied to third-party scripts. Tailwind via CDN (`cdn.tailwindcss.com`) is meant for development; for production a local Tailwind build followed by a restrictive CSP is preferable. With the current Vue template strings `'unsafe-eval'` (runtime compiler) and `'unsafe-inline'` would be needed, so the CSP would offer little protection now: that is why I did not enable it.
- **Reset token** stored in plain text (24 h, single use): needed in plain text because `send-pending-mail` may resend the link. Acceptable; alternative: regenerate it at every resend and store the hash.
- **Upload** — blocklist and content check: resolved (see "Update: upload and logs"). Antivirus scanning is still absent.
- **Maximum upload and body**: check that PHP `upload_max_filesize`/`post_max_size` are consistent with `MAX_UPLOAD_MB`.
- **dompdf 1.2.1** (`vendor-extra/`): old; upgrade to 3.x. `isRemoteEnabled` is already `false` (correct).
- **Composer dependencies**: run `composer audit` where the network allows it and update periodically. Versions in the lock: slim 4.15.2, slim/psr7 1.8.0, firebase/php-jwt 7.1.0, monolog 3.10.0, php-di 7.1.1, meekrodb 3.1.5, respect/validation 2.4.12.
- **Logs** — rotation resolved; it remains to verify that `var/log` is not exposed by the web server.
- **Automated tests**: `tests/security/` (see README) and the workflow `.github/workflows/ci.yml` run them on every push together with PHP lint and `composer audit`. Every new endpoint that receives ids from the client should have a "user of another company" test case.

## Audit limits

- The fixes were verified with an end-to-end suite (107 checks) on MariaDB 10.11, PHP 8.2 and demo data, in `development` mode; the JWT secret guard was also tested in `production`. A full browser run with the frontend was not tested, nor was real email sending.
- `composer audit` could not be run from the session (Packagist unreachable): it is run by the GitHub CI. If it reports vulnerabilities, the indicated libraries must be updated.
- Read in full or in large part: authentication, middleware, `AccessService`, `UserService`, `EmployeeService`, `FileController/Service`, main controllers, routes, `ScheduleService`, `ExportService` (queries), `SmtpMailer`, frontend (HTTP client, store, sink search). **Not examined in depth**: `CronService` (no execution of external commands found), `InvoiceXmlService`, `ProjectService`/`TimesheetService` beyond the points cited, and the code in `vendor-extra/` (apart from the dompdf version).
- No dynamic penetration testing, no verification of the real Synology/Cloudflare configuration.

## Modified files

Backend: `public/index.php`, `public/.htaccess`, `.gitignore`, `data/upload/.gitkeep`, `SECURITY-AUDIT.md`, `tests/security/*`, `.github/*`, `bin/seed-fake-data.php`, `src/Mail/SmtpMailer.php`;
`src/Controllers/{Auth,Client,Employee,File,Issue,Quotation,Task,Timesheet}Controller.php`;
`src/Middleware/JwtMiddleware.php`;
`src/Services/{Access,Auth,Client,Dashboard,Employee,Holiday,Invoice,Issue,Quotation,Task,Timesheet,User}Service.php`.
Frontend: `index.html`, `.htaccess`, `js/vendor/*` (new).

## Update: upload and logs

- **Upload**: files with executable/script extensions are rejected (also as an intermediate extension, e.g. `fattura.php.pdf`), as are files with executable content (Windows/Linux/macOS) whatever the name, and pdf/png/jpg/gif/docx/xlsx/pptx/zip files whose signature does not match the extension. Files still stay outside the web folder and are downloaded only as attachments.
- **Logs**: daily rotation (`var/log/app-YYYY-MM-DD.log`), last 14 days, permissions 0640. The old `app.log` can be deleted.

## Update: log of sensitive actions

New `audit_log` table (in `sql/upgrade-2026_12-sicurezza.sql`) and `GET /api/audit-log` endpoint (Admin: own company; SuperAdmin: all). It records logins, password resets, user/role/company management, deletions, uploads, export/import and cron with user, IP and outcome (including 403 denials). Never passwords, tokens or field values. Retention `AUDIT_RETENTION_DAYS` (default 365). Operational checklist: `GO-LIVE.md`.
