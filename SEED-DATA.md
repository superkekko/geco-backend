🇬🇧 English · [🇮🇹 Italiano](SEED-DATA.it.md)

# GECO — Fake data for demo/testing (`seed-fake-data.php`)

Generates a complete company with realistic data (users, employees,
clients, quotes, projects, tasks, issues, invoices) to try out the app
without having to enter everything by hand. Intended only for development/testing — see
the warnings below.

## Usage

```
cd geco-be
php bin/seed-fake-data.php --size=demo --yes
```

- `--size` — `demo` (default), `small` or `medium`. Bigger = more rows
  generated in each table (users, clients, projects, tasks...).
- `--yes` — mandatory. Without it, the script just stops, without
  deleting anything: it is the safety net against launching it by mistake.
- `--lang` — `it` (default) or `en`. With `en` the demo company gets the English
  profile (USD, PDF only, no VAT number/PEC), names and addresses come from
  the US Faker locale, free texts (proposals, invoice lines) are in English and the
  users' interface language is English. Statuses and types (`Aperto`, `Da fare`...)
  stay the Italian values stored in the DB: the interface translates them on display.
  Example: `php bin/seed-fake-data.php --size=demo --lang=en --yes`

If you launch it with no additional arguments, or with an invalid size, it prints
the list of allowed options and stops.

## What it generates

For each run, ONE company containing:

| Size     | Users | Employees | Clients | Quotes | Projects | Tasks | Issues | Invoices |
|----------|-------:|-----------:|--------:|-----------:|---------:|-----:|------:|--------:|
| demo     | 8      | 6          | 3       | 5          | 4        | 20   | 15    | 5       |
| small    | 15     | 12         | 8       | 15         | 10       | 80   | 60    | 15      |
| medium   | 25     | 20         | 15      | 30         | 20       | 200  | 150   | 30      |

Users are distributed across the business roles (Project Manager, Tech
Leader, Project Supervisor, Seller, Seller Supervisor, Accounting, Human
Resource, User), one of each in rotation. One employee out of three is
linked to an existing user, as happens in real life. Invoices:
about two thirds are generated already confirmed, the rest left as
drafts (also useful to test the edit lock on confirmed
invoices).

It also includes the company's first SaaS subscription invoice (generated
automatically by `CompanyService::create()`, as for a real company).

## Password

**All** generated users (including the company Admin) have the
same fixed password:

```
Demo1234!
```

The Admin's username is printed at the end of the run (e.g.
`admin-demo`), as are all the others (`u-demo-1`, `u-demo-2`, ...
in the order in which the roles listed above appear — the first one generated is
always Project Manager, then Tech Leader, and so on in rotation). If you
need to know the username of a specific role without counting by hand:

```sql
SELECT usr_id, name, gruppo FROM user WHERE company_id = (SELECT MAX(id) FROM company);
```

## ⚠️ What it deletes

The script **deletes before regenerating**: companies, users (except
SuperAdmin accounts), clients, employees, projects, tasks, issues, quotes,
invoices and the respective linked tables (notes, details, watchers,
timesheets, schedules...). Every time you launch it you start from scratch; nothing
accumulates.

**Never touched**: **SuperAdmin** accounts (platform identity,
not test data) and the **`cron`** table (configuration, not test
data).

## ⚠️ Development/testing only

The script refuses to start if `APP_ENV` in `.env` is not
`development` — it must never run, and should not even be
present, in a production environment. Remove it (or exclude it from the
release package) before a live deploy.

## Troubleshooting

**`PHP Parse error: syntax error, unexpected '|', expecting variable`**
(or similar unrecognized syntax errors) — the `php` you are using
from the command line is older than the required one (8.2+, see
`composer.json`). This often happens when the web server's PHP-FPM and the system
`php` invoked from the terminal are two different installations (common on
Synology). Check with:

```
php -v
```

If it is below 8.2, use the full path to the right version, e.g.:

```
/usr/local/bin/php8.2 bin/seed-fake-data.php --size=demo --yes
```

**It stops on an `Errore durante 'creazione company'` or similar** — it is
usually an outdated database schema problem: see
`INSTALL.md` and make sure you applied `sql/00-fresh-install.sql` (or,
if the DB already existed before, the individual `sql/2026_07_*.sql` migrations
listed there) — in particular those on `company` (tax columns) and
`user` (`passwd_hash`), the most likely if they were never applied.

**It stops on a `Rifiutato: APP_ENV non è 'development'`** — this is intended,
see above. Do not force it in production.
