🇬🇧 English · [🇮🇹 Italiano](DEVELOPMENT.it.md)

# GECO — Development and maintenance guide

Document for whoever needs to modify or extend GECO. To install the application
see [`INSTALL.md`](INSTALL.md).

## 1. Overview

GECO is a multi-company (multi-tenant) application for managing clients,
quotations, projects, tasks, issues, timesheets, planning and invoices. It is
split into two independent projects that talk only via REST/JSON API:

```
Browser ──► geco-fe (static files, Vue 3)
   │
   └─ fetch + JWT ──► geco-be  public/index.php (Slim 4)
                         │  Middleware: CORS → JSON body → JWT
                         ▼
                      Controller  (permissions, validation, HTTP)
                         ▼
                      Service     (business logic, MeekroDB queries)
                         ▼
                      MySQL / MariaDB
```

| | Backend `geco-be` | Frontend `geco-fe` |
|---|---|---|
| Language | PHP 8.2+, `declare(strict_types=1)` | JavaScript ES modules |
| Framework | Slim 4, PHP-DI, MeekroDB, firebase/php-jwt, Monolog | Vue 3 (Options API with `setup()`), Vue Router 4 |
| Style/UI | — | Tailwind via CDN, components in `js/components` |
| Build | `composer install` | none |

## 2. Folder structure

**Backend**

| Path | Contents |
|------|----------|
| `public/index.php` | Single HTTP entry point; `.htaccess` forwards everything here |
| `config/dependencies.php` | DI container: settings (`settings`), logger, DB connection, services, controllers |
| `config/routes.php` | **All** API routes |
| `config/middleware.php` | Middleware stack and error handling |
| `src/Controllers` | One per module; they extend `BaseController` |
| `src/Services` | Business logic, one class per domain |
| `src/Middleware` | `CorsMiddleware`, `LocaleMiddleware`, `JsonBodyParserMiddleware`, `JwtMiddleware`, `JsonErrorHandler` |
| `src/Mail`, `src/Support` | SMTP client; utilities (`CronExpression`, `I18n`) |
| `bin/` | Command-line scripts: `cron-master.php` and jobs, seeds |
| `sql/` | `00-fresh-install.sql` (full schema) and `migrations/` (updates for existing databases) |
| `resources/mail-templates` | HTML email templates (Italian in the root, English in `en/`) |
| `resources/lang/en.php` | Italian → English translation catalog of outgoing messages |
| `tests/` | `tests/security` (end-to-end, needs a test DB) and `tests/i18n` (translator, no DB) |
| `vendor-extra/` | Hand-copied libraries (not from Composer): `dompdf` (invoice PDFs), `fatturapa` (electronic invoice XML), `fakerphp` (fake data) |
| `data/upload`, `var/log`, `var/cache` | Attachments, logs, container cache (not versioned) |

**Frontend**

| Path | Contents |
|------|----------|
| `index.html` | Loads Tailwind, importmap (Vue/Vue Router from unpkg), `js/app.js` |
| `js/config.js` | `API_BASE_URL` |
| `js/router.js` | Routes; `meta.public` marks pages without login |
| `js/auth/authStore.js` | Session (token in `localStorage`), login, password recovery, refresh |
| `js/api/*.js` | One client per module; `http.js` handles token, errors and retry on 401 |
| `js/views/<module>/` | List (`*ListView`), detail (`*DetailView`), modals (`*FormModal`) |
| `js/components/` | `DataTable`, `Modal`, `ConfirmDialog`, `SearchInput`, `PaginationBar`, `StatusBadge`, `FileList`, `NoteList`, `WatcherList`, `NumericInput`, `NotificationBell`, dashboard charts |
| `js/layout/AppShell.js` | Sidebar, topbar, menu with role-based visibility |
| `js/utils` | `format.js`, `roles.js`, `usePaginatedList.js` |

## 3. How the backend works

### Lifecycle of a request

1. `JwtMiddleware` (only on the protected route group) validates the
   `Authorization: Bearer …` header and puts the `current_user` attribute on the request,
   read by controllers with `$this->currentUser($request)`.
2. The controller checks permissions, validates input and calls a service.
3. The service runs the queries and returns data or a `['success' => …]` array.
4. The controller responds with the `BaseController` helpers: `ok`, `created`,
   `noContent`, `badRequest`, `unauthorized`, `forbidden`, `notFound`.

Errors are always JSON: `{ "error": "message" }`, plus
`"validation": [...]` for validation errors. The frontend reads
`error` to show the message.

### Authentication

- `POST /api/auth/login` returns `access_token` (8 hours), `refresh_token`
  (7 days) and the user data. On a 401, the frontend calls
  `POST /api/auth/refresh` and repeats the request only once.
- **The JWT payload contains the user's group and company**: if you change a
  user's roles, the change only takes effect when the token is renewed
  (after the access token's lifetime at most) or on the next login.
- After `MAX_FAILED_ATTEMPTS` wrong passwords the account becomes `valid = 0`.
- **Password recovery**: `POST /api/auth/forgot-password` (body `{email}`)
  generates a token in `user.token_reset` valid 24 hours and sends the link;
  `POST /api/auth/reset-password` (body `{token, password, password_confirm}`)
  consumes it. `user.reset_password` is `1` for a reset requested by the user and
  `2` for the first login of a newly created user; in both cases the link
  leads to the same frontend page (`/#/recupera-password/:token`).
  `AuthController::validatePasswordStrength` and `PASSWORD_RULES` in
  `ResetPasswordView.js`/`ProfileView.js` must stay aligned.

### Multi-tenancy and authorizations

Every piece of data belongs to a company (`company_id`) and **every query must filter
by `company_id`**. Authorizations have two levels, both in
`AccessService`:

1. **Action permissions** — `canDo($user, 'client-add')`. The role →
   permissions map is `$rolePermissions`. `Admin` and `SuperAdmin` have the wildcard `*`.
   There are only write/action permissions plus `company-read` and `user-view`.
2. **Data scope** — `canAccessResource($user, $id, 'client')` and
   `getAccessibleIds(...)` decide *which records* the user sees (for example a
   Project Manager sees the projects they are involved in). **Reading data is
   governed here, not by permissions.**

The `SuperAdmin` role never sees companies' internal data: it manages
companies, their subscriptions and SaaS invoices (`company_id = 0`).

### The `action` update convention

Many resources have a single `PUT /resource/{id}` that, depending on the `action` field
of the body, performs different operations (edit data, change status, add
a note, add a contact…). The controller dispatches with a `match`. Before
adding or removing an action, check in `fe/js/api/<module>.js` which
values the frontend sends.

### Scheduled jobs

`bin/cron-master.php` runs every minute from the system cron, reads the `cron`
table and launches the jobs whose `time_esecuzione` field matches the current
minute. `CronExpression` only supports `*`, exact values, lists (`1,2,5`) and
steps (`*/5`): **not** ranges (`1-5`).

The `CronService::jobRegistry()` registry links each `job_key` to the code to
run; the SuperAdmin Cron panel lets you enable/disable a
job, change its schedule and run it immediately.

### Email and notifications

- `MailService` sends transactional emails with the templates in
  `resources/mail-templates`. With SMTP not configured it skips sending and logs.
- In-app notifications are rows of the `events` table created with
  `EventService::addEvent()`; the email digest groups them by user.

### Languages (i18n)

- The interface language is per user (`user.lang`, `it|en`, default `it`). Each company has a profile: `it` (SDI XML +
  PDF, VAT/PEC required, EUR only) or `en` (PDF only, EUR/USD, VAT/PEC optional); each invoice keeps the
  language and currency it was issued with.
- **Source texts stay in Italian.** `Geco\Support\I18n` translates outgoing messages using the catalog
  `resources/lang/en.php`, which has two sections: `exact` (identical text → translation) and `templates` (texts with
  `{name}` placeholders, also valid for already interpolated strings). A text with no catalog entry is returned unchanged.
- **Response language**: `Accept-Language` header (always sent by the frontend, even before login; read by
  `LocaleMiddleware`), otherwise `user.lang` from the JWT (`JwtMiddleware`), otherwise `it`.
- **What gets translated**: only the values of the JSON keys `error`, `message`, `validation`, `errors`, `warnings`,
  `ultimo_esito`, `summary` (`I18n::translatePayload`). User data (names, descriptions, notes) is never translated.
- **Notifications**: translated at read time, not at creation. **Emails**: in the recipient's language
  (`user.lang`), using the templates in `resources/mail-templates/en/` (the Italian ones are in the root). The **cron digest**
  uses `I18n::using($lang, fn)` with each recipient's language.
- **Stored values** (statuses, document types…) stay in Italian in the database: only the frontend translates them, for
  display.

## 4. How the frontend works

- **Routes**: all in `js/router.js`, with lazy loading (`() => import(...)`).
  Routes with `meta.public: true` do not require login and are shown full
  page, without sidebar (`js/app.js`).
- **API calls**: always through `js/api/*.js` → `http.js`, never a direct
  `fetch` from views. The only exceptions are the public calls in
  `authStore.js` (login, refresh, password recovery), which have no token to
  attach.
- **Lists**: `DataTable` + `SearchInput` + `PaginationBar` + the
  `usePaginatedList` composable.
- **Role-based visibility**: the menu list is in `js/layout/AppShell.js`
  (`roles` field). It is only *presentation*: real security is in the backend, but
  the two lists must be kept consistent by hand.

## 5. Recipes

### Adding an endpoint

1. Write the method in the service (`src/Services/…`) and, if needed, the controller.
2. Register the route in `config/routes.php` (in the protected group if it requires
   login).
3. In the controller: `canDo()` for action permissions and `canAccessResource()`
   for the individual record.
4. Add the method to the `js/api/<module>.js` client **and use it**: an endpoint
   with no caller is dead code.

### Adding a page

Create the view in `js/views/<module>/`, add the route in `router.js` and, if
needed, the menu entry in `AppShell.js` (with `roles`).

### Adding a permission or a role

Add the name to `$rolePermissions` (`AccessService`) and **actually check it**
with `canDo()` somewhere: a permission that is assigned and never checked does
nothing. Also update `USER_ROLES` in `js/api/users.js` and the `roles` lists of
`AppShell.js` and `js/utils/roles.js`.

### Changing the database schema

Schema changes go through migrations (`src/Support/Migrator.php`). For every change:

1. Add a file `sql/migrations/NNNN_description.sql` (next number, applied in
   order), **idempotent** (`ADD COLUMN IF NOT EXISTS`, `ADD KEY IF NOT EXISTS`,
   `CREATE TABLE IF NOT EXISTS`, `INSERT IGNORE`). Statements end with `;` at the
   end of a line; `--` comments are allowed. "Already exists" errors are ignored.
2. Apply the same change to `sql/00-fresh-install.sql` **and** add the migration
   name to the `INSERT IGNORE INTO schema_migrations` list at the end, so new
   installations start already up to date.
3. Existing installations get it on the first request after the update (or with
   `php bin/migrate.php`). Add a check to `tests/migrations/test_migrations.php`
   if the migration moves data.
4. Mention it in the release notes.

### Adding a cron job

1. Write the logic in a service.
2. Add an entry to `CronService::jobRegistry()` and the summary text
   in the outcome `match`.
3. Register the job in the table: `INSERT` in `00-fresh-install.sql` **and** in a
   migration.
4. Update the jobs table in `INSTALL.md`.

### Adding an email

Add the template in `resources/mail-templates` (and the English version in
`resources/mail-templates/en/`), a method in `MailService` (use `render()` and
`dispatch()`) and call it from the relevant service without making the
main operation fail if sending fails.

### Adding a translated message

Write the text **in Italian** in the code, then add it to `resources/lang/en.php`: in `exact` if it is fixed, in
`templates` if it contains variable values (`{name}` placeholders). In the code use `I18n::t('Text {n}', ['n' => $n])`
when the text does not go through an already translated JSON key (see above). Check with `php tests/i18n/test_i18n.php`.

### Adding a language

1. Create `resources/lang/<xx>.php` with the same structure as `en.php`.
2. Add `<xx>` to `I18n::SUPPORTED` (`src/Support/I18n.php`).
3. Create `resources/mail-templates/<xx>/` with the translated templates.
4. Add the language file in the frontend (`js/i18n/locales/<xx>.js`) and register it.
5. Extend `tests/i18n/test_i18n.php` and the end-to-end checks in `tests/security`.

## 6. Conventions

- Comments in Italian. They explain **why**, not what the line does. Do not mention
  old versions of the app or files that no longer exist.
- No commented-out code and no `TODO` left in the code: open a task
  (for example in the TaskBoard) and remove the comment.
- PHP: `declare(strict_types=1)`, 4-space indentation, no tabs.
- Every endpoint, service method, permission and table must have a caller.

### Looking for dead code

Before each release it is worth repeating these checks:

```
# PHP methods defined but never called (search by name)
grep -rn "function methodName" src && grep -rn "methodName" src config bin

# routes with no caller in the frontend: compare config/routes.php
# with the http.* calls in fe/js/api/

# JS files imported by nobody
grep -rn "fileName" fe/js fe/index.html

# syntax check
for f in $(find src config bin public -name '*.php'); do php -l "$f"; done
for f in $(find js -name '*.js'); do node --check "$f"; done
```

## 7. Known weak points and recommended improvements

| Topic | Situation | Suggestion |
|-------|-----------|------------|
| Automated tests | End-to-end security tests (`tests/security`) and translator tests (`tests/i18n`) exist; PHPUnit unit tests are missing | Start from `AccessService`, `CronExpression`, `AuthService` |
| Unused dependency | `respect/validation` is in `composer.json` but not used | `composer remove respect/validation` |
| Frontend from CDN | Vue and Vue Router come from `unpkg.com` with a floating version (`vue@3`) and Tailwind from the development CDN | Pin versions (e.g. `vue@3.5.x`) or copy the files locally; consider a build for Tailwind |
| Permissions in the JWT | Role and company are in the token | Acceptable with 8-hour tokens; shorten the lifetime if faster revocation is needed |
| Cron | No ranges (`1-5`) | Extend `CronExpression` if needed |
| Duplicated roles | Role/menu lists are in `AccessService`, `AppShell.js` and `roles.js` | Expose the user's permissions from the API and use them in the frontend |

## 8. Security: things not to forget

- `.env` must never go into an archive or git; it contains `JWT_SECRET` and the
  credentials. If it ended up in a shared archive, change the secret and the
  passwords.
- Do not leave test or diagnostic files inside `public/` on the server: they are
  reachable by anyone.
- `bin/seed-fake-data.php` is destructive: it must not exist in production.
- Queries go through MeekroDB with placeholders (`%s`, `%i`, `%ls`): never
  concatenate user input into an SQL string.
