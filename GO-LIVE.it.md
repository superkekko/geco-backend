[🇬🇧 English](GO-LIVE.md) · 🇮🇹 Italiano

# Checklist di go-live

Da spuntare una volta, prima di aprire GECO agli utenti reali. Le voci sono in
ordine: prima i segreti, poi l'infrastruttura, poi le prove. Per i dettagli
tecnici vedi `INSTALL.md` (installazione) e `SECURITY-AUDIT.md` (esiti dell'audit).

## 1. Segreti (da fare sempre, anche se «non è successo niente»)

L'archivio ricevuto per l'audit conteneva un `.env` reale, `var/log/app.log` e
`data/upload/`: considera quei segreti esposti.

- [ ] `JWT_SECRET` nuovo, casuale e lungo (`php -r 'echo bin2hex(random_bytes(32));'`). Cambiarlo chiude tutte le sessioni.
- [ ] Password dell'utente database cambiata, e `DB_PASSWORD` aggiornata nel `.env`
- [ ] Password SMTP cambiata (`MAIL_PASSWORD`) se era quella nell'archivio
- [ ] `.env` mai committato su GitHub (è già in `.gitignore`: verifica con `git ls-files | grep .env`)
- [ ] Vecchio `var/log/app.log` cancellato dal server (contiene username, email, percorsi)
- [ ] Nel database di produzione nessun utente demo (`admin-demo`, `u-demo-*`) e nessun dato fittizio; `bin/seed-fake-data.php` non presente sul server

## 2. Configurazione applicativa (`.env`)

- [ ] `APP_ENV=production`
- [ ] `APP_URL` e `CORS_ORIGINS` = indirizzo https reale del frontend (solo quello)
- [ ] `MAX_FAILED_ATTEMPTS`, `LOCKOUT_MINUTES`, `RATE_LIMIT_LOGIN_PER_IP`: valori di default ok (5 / 15 / 20)
- [ ] `CLIENT_IP_HEADER`: **vuoto** se il backend è esposto direttamente; `CF-Connecting-IP` se sta dietro Cloudflare Tunnel **e** non è raggiungibile in altro modo. Sbagliarlo = tutti gli utenti condividono lo stesso IP (e il limite scatta per tutti) oppure il limite si aggira
- [ ] `AUDIT_RETENTION_DAYS` (default 365): per quanto tempo conservare il registro azioni
- [ ] SMTP configurato e provato con un recupero password reale
- [ ] Cron di sistema attivo e i job visibili nel pannello **Cron**

## 3. Database

- [ ] Installazione nuova: `sql/00-fresh-install.sql`. Installazione esistente: eseguiti `sql/upgrade-2026_09-pulizia.sql`, `sql/upgrade-2026_12-sicurezza.sql` e `sql/upgrade-2026_12-i18n.sql` (rieseguibili senza danni; chiude le sessioni attive, tutti rifanno il login una volta)
- [ ] Utente applicativo con soli privilegi su schema `geco` (SELECT/INSERT/UPDATE/DELETE; niente DROP/ALTER/FILE/SUPER)
- [ ] Database non raggiungibile da Internet (porta 3306 non esposta)
- [ ] Backup automatico di database **e** `data/upload`, e **prova di ripristino** fatta almeno una volta

## 4. Server e rete

- [ ] HTTPS valido su frontend e backend; redirect HTTP→HTTPS attivo
- [ ] Document root del backend = `public/`; del frontend = la cartella del frontend (niente altro)
- [ ] Da fuori rete, questi indirizzi rispondono 403/404: `/.env`, `/vendor/composer.json`, `/var/log/`, `/data/`, `/composer.json`, `/sql/`
- [ ] Permessi: `.env` 600; `var/` e `data/upload/` scrivibili solo dall'utente web (non 777)
- [ ] `composer install --no-dev --optimize-autoloader` eseguito (niente dipendenze di sviluppo)
- [ ] PHP: `display_errors=Off`, `upload_max_filesize` e `post_max_size` coerenti con `MAX_UPLOAD_MB`
- [ ] Facoltativo ma consigliato con Cloudflare: regola di rate limiting su `/api/auth/*` come secondo livello

## 5. GitHub

- [ ] Branch `main` protetto (con «Require review from Code Owners» se lavori in più persone)
- [ ] Secret scanning e Dependabot alerts attivi nelle impostazioni dei repo
- [ ] Ultima esecuzione della CI (Actions) verde, incluso `composer audit`

## 6. Prove finali, da browser

Con due company di prova e un utente per ruolo (Admin, HR, User):

- [ ] Un Admin della company A **non vede** nulla della company B (utenti, clienti, progetti, fatture, file)
- [ ] Un utente con ruolo base non vede voci di menu né dati riservati (HR, fatture, utenti)
- [ ] Recupero password: l'email arriva, il link funziona una volta sola, la vecchia password non vale più
- [ ] 5 password sbagliate → account bloccato per 15 minuti (messaggio chiaro), poi di nuovo accessibile
- [ ] Upload di un PDF e di un'immagine ok; un `.php` o `.exe` viene rifiutato; il download funziona
- [ ] Fattura: creazione, PDF e XML si generano
- [ ] Il registro azioni (`GET /api/audit-log`, da Admin) mostra i login e le modifiche appena fatte
- [ ] Un job cron lanciato a mano dal pannello va a buon fine

## 7. Dopo l'apertura

- [ ] Primo giorno: guarda `var/log/app-AAAA-MM-GG.log` per errori inattesi
- [ ] Ogni settimana per il primo mese: scorri il registro azioni cercando accessi falliti ripetuti, `status` 403 anomali, export o cancellazioni inattese
- [ ] Aggiorna le librerie quando Dependabot propone un aggiornamento di sicurezza
- [ ] Ogni 6–12 mesi: ruota `JWT_SECRET`/password e rifai la prova di ripristino del backup

## Registro delle azioni sensibili

Cosa viene registrato in `audit_log`: accessi riusciti e falliti, logout, richiesta e
completamento del reset password; creazione/modifica/eliminazione di utenti (con
il ruolo assegnato), company, dipendenti, fatture; eliminazione di progetti, task,
ticket, clienti, preventivi, pianificazioni; upload ed eliminazione file;
export/import massivi; modifiche ai job cron. Per ogni voce: chi, quando, IP,
azione, risorsa e **esito** (anche i tentativi negati con 403).
Non vengono mai registrati password, token o il contenuto dei campi modificati
(solo i nomi dei campi, più il valore di ruolo/stato). I nomi utente digitati nei
login falliti sono registrati solo se esistono davvero.

Consultazione: `GET /api/audit-log` (Admin: la propria company; SuperAdmin: tutte)
con filtri `usr_id`, `action` (prefisso, es. `auth.`), `from`, `to`, `company_id`
(solo SuperAdmin), `limit`, `offset`. Oppure direttamente dal database:

```sql
SELECT tms, usr_id, action, target, status, ip FROM audit_log ORDER BY id DESC LIMIT 50;
```
