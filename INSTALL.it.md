[🇬🇧 English](INSTALL.md) · 🇮🇹 Italiano

# GECO — Guida all'installazione

Come installare GECO da zero (server di produzione o ambiente di test) e
come metterlo in sicurezza. Per lavorare sul codice vedi
[`DEVELOPMENT.it.md`](DEVELOPMENT.it.md); per l'uso dell'applicazione vedi
[`GUIDA-UTENTE.md`](https://github.com/superkekko/geco-frontend/blob/main/GUIDA-UTENTE.md) nel repository frontend.

GECO è composto da due parti indipendenti:

| Parte | Cartella | Tecnologia | Build |
|-------|----------|------------|-------|
| Backend (API REST) | `geco-be` | PHP 8.2+, Slim 4, MySQL/MariaDB | `composer install` |
| Frontend | `geco-fe` | Vue 3 + Tailwind via CDN, file statici | nessuno |

## 1. Requisiti

**Server backend**

- PHP **8.2 o superiore** con le estensioni `pdo_mysql`, `mbstring`, `zip` e `gd`
  (la `gd` serve per il ritaglio degli avatar).
- `allow_url_fopen` attivo e accesso in uscita a `date.nager.at`: il
  calendario delle festività, usato dai timesheet, viene scaricato da lì e
  poi tenuto in cache per 30 giorni.
- MySQL 8 o MariaDB 10.5+.
- [Composer](https://getcomposer.org/) per installare le dipendenze.
- Apache con `mod_rewrite` (il file `public/.htaccess` è già pronto). Con
  Nginx serve l'equivalente: inoltrare tutto ciò che non è un file a
  `public/index.php`.

**Server frontend**

- Un qualsiasi web server statico. Nessun Node, nessuna build.
- I browser degli utenti devono poter raggiungere `cdn.tailwindcss.com`,
  `fonts.googleapis.com` e `unpkg.com` (da cui `index.html` carica Vue e Vue Router): senza
  Internet lato utente l'interfaccia non si carica.

**Email (consigliato)**: un account SMTP. Senza, l'app funziona ma non può
spedire i link di primo accesso, il recupero password e il digest notifiche.

## 2. Database

```sql
CREATE DATABASE geco CHARACTER SET utf8mb4;
CREATE USER 'geco'@'%' IDENTIFIED BY '<password forte>';
GRANT ALL ON geco.* TO 'geco'@'%';
FLUSH PRIVILEGES;
```

Carica lo schema: **un solo file**, contiene tutte le tabelle e la
registrazione dei 5 job cron.

```
mysql -u geco -p geco < geco-be/sql/00-fresh-install.sql
```

Non esiste un sistema di migrazioni: vedi in `DEVELOPMENT.it.md` come gestire
le modifiche future allo schema.

## 3. Backend

```
cd geco-be
composer install --no-dev --optimize-autoloader
cp .env.example .env
mkdir -p data/upload var/log var/cache
```

Le cartelle `data/upload` (allegati) e `var/` (log e cache) devono essere
**scrivibili dall'utente con cui gira PHP** (es. `www-data`).

Il **document root** del web server deve puntare a `geco-be/public`, non alla
radice del progetto: così `.env`, `src`, `sql` e `data` non sono raggiungibili
via web.

### Variabili del file `.env`

| Variabile | Significato |
|-----------|-------------|
| `APP_ENV` | `development` in test, **`production` in produzione**. In produzione gli errori PHP non vengono mostrati a video e il container viene compilato in `var/cache`. |
| `APP_URL` | URL pubblico del **frontend**, senza slash finale (es. `https://geco.miodominio.it`). Viene usato per costruire i link nelle email (`<APP_URL>/#/recupera-password/<token>`): se è sbagliato, i link ricevuti dagli utenti non funzionano. |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Credenziali create al punto 2. |
| `JWT_SECRET` | Stringa lunga e casuale: `openssl rand -hex 32`. **Non riutilizzare mai** quella dell'esempio. Cambiarla disconnette tutti gli utenti. |
| `JWT_EXPIRY_HOURS` / `JWT_REFRESH_DAYS` | Durata dell'access token (default 8 ore) e del refresh token (default 7 giorni). |
| `CORS_ORIGINS` | URL del frontend, uguale a come lo scrive il browser (schema + host + porta). Più valori separati da virgola. |
| `MAX_FAILED_ATTEMPTS` / `LOCKOUT_MINUTES` | Password errate consecutive dopo le quali l'account viene bloccato per `LOCKOUT_MINUTES` minuti (default 5 / 15). Il blocco scade da solo. |
| `RATE_LIMIT_LOGIN_PER_IP` / `RATE_LIMIT_WINDOW_MINUTES` | Login falliti massimi per IP nella finestra (default 20 / 15 min); oltre: risposta 429. |
| `CLIENT_IP_HEADER` | Lascialo vuoto se il backend è esposto direttamente. Se sta dietro un proxy/tunnel fidato (es. `CF-Connecting-IP`) impostalo, altrimenti tutti gli utenti condividono lo stesso IP e il limite scatta per tutti. |
| `UPLOAD_PATH` / `MAX_UPLOAD_MB` | Cartella e limite per gli allegati. Se `UPLOAD_PATH` è vuoto usa `data/upload` (in generale, una variabile lasciata vuota nel `.env` usa il suo valore di default). |
| `MAIL_*` | SMTP per le email. Con `MAIL_HOST` vuoto gli invii vengono saltati e scritti nel log come warning, senza far fallire le richieste. |
| `SAAS_PROVIDER_*` | Dati fiscali di chi gestisce la piattaforma: compaiono come emittente sulle fatture di abbonamento generate per i tenant. Compilali prima di creare la prima company. |

Nota: `DB_ROOT_PASSWORD` presente in `.env.example` serve solo a un eventuale
ambiente Docker e non è letta dall'applicazione.

**Formato del `.env`.** Una riga `CHIAVE=valore`; password e segreti possono contenere
qualsiasi carattere (`=`, `|`, `!`, `$`, `#`...). Un commento inizia con uno spazio seguito
da `#` (`DB_HOST=localhost  # nota`). Se un valore contiene ` #` (spazio + cancelletto) o
inizia con un apice, va scritto tra apici: `MAIL_PASSWORD="la mia # pass"` (tra doppi apici
`\"` e `\\` sono escape; gli apici singoli sono letterali). I valori sono sempre letti come testo.

## 4. Primo SuperAdmin

Il primo utente non può essere creato dall'interfaccia: si semina da riga di
comando, una sola volta.

```
php bin/seed-first-superadmin.php <usr_id> "<nome>" <email>
```

Se l'SMTP è configurato arriva l'email con il link per scegliere la password;
altrimenti il link viene **stampato a terminale** (valido 24 ore). Il comando
è idempotente: si rifiuta di ripartire se un SuperAdmin esiste già.

### 4b. Installazione standalone (una sola company, senza SuperAdmin)

Per un'azienda che usa GECO solo per sé non servono SuperAdmin né piattaforma SaaS.
Imposta `STANDALONE=1` nel `.env` e, **al posto** del passo precedente, esegui (una sola volta):

```
php bin/seed-first-admin.php <usr_id> "<nome>" <email> "<ragione sociale>" [--lingua=it|en] [--piva=...] [--pec=...] [--valuta=EUR|USD]
```

Le company italiane (default) richiedono P.IVA e PEC. Il comando crea l'unica company e il
suo Admin (link di primo accesso via email o stampato a terminale).

In modalità standalone l'Admin modifica l'anagrafica company, lingua/valuta e usa il pannello
**Cron**; creazione di altre company, fatture di abbonamento e limite posti sono disattivati.

**Cambio di modalità.** `STANDALONE` è una modalità di installazione, non di dati: se il database
contiene già più company o un SuperAdmin, l'applicazione **non si avvia** (HTTP 503, dettagli nel log del server).
- *SaaS → standalone*: non è un passaggio in-place; si esportano i dati e si reinstalla.
- *Standalone → SaaS*: togli `STANDALONE` dal `.env` e aggiungi il SuperAdmin con
  `php bin/seed-first-superadmin.php`.

## 5. Frontend

```
cd geco-fe
cp js/config.js.example js/config.js
```
### Variabili del file `config.js`

| Variabile | Significato |
|----------|---------|
| `API_BASE_URL` | URL pubblico delle API (deve terminare con `/api`, es. `https://api.miodominio.it/api`). Verifica che l'indirizzo con cui gli utenti aprono il frontend sia **identico** a `CORS_ORIGINS` (e a `APP_URL`) nel `.env` del backend. |

Il frontend usa la navigazione con `#` (es. `https://…/#/projects`): non
richiede alcuna regola di rewrite sul web server.

## 6. Cron: una sola voce

Tutta la pianificazione è gestita dall'applicazione (pannello **Cron** del
SuperAdmin). Nel cron di sistema serve **una sola riga**, ogni minuto:

```
* * * * * php /percorso/a/geco-be/bin/cron-master.php
```

L'utente che esegue il cron deve poter scrivere in `var/log` e leggere il
`.env`. Su Synology: Pannello di controllo → Utilità di sistema → Pianificazione
attività → Attività definita dall'utente → ricorrenza ogni minuto.

I job registrati dallo schema (orari modificabili dal pannello Cron):

| Job | Cosa fa | Orario iniziale |
|-----|---------|-----------------|
| `send-pending-mail` | Rispedisce le email di primo accesso/reset rimaste in sospeso | ogni 5 minuti |
| `send-notifications` | Digest email delle notifiche | giorni feriali, 08:00 |
| `cleanup-orphan-files` | Toglie dal disco gli allegati di record cancellati | ogni giorno, 02:30 |
| `purge-project-forecasts` | Ripulisce i previsionali di progetto scaduti | ogni giorno, 03:00 |
| `generate-saas-invoices` | Genera le fatture di abbonamento in scadenza | ogni giorno, 04:00 |

Dopo il primo giro verifica dal pannello Cron (`/#/cron`, da SuperAdmin) che i
5 job compaiano e che dopo la prima esecuzione lo stato non sia `idle`.

## 7. Primo accesso e prima company

1. Accedi come SuperAdmin.
2. Da **Company** crea la prima company reale: vengono creati anche il suo
   primo utente Admin (che riceve l'email di primo accesso) e la prima fattura
   di abbonamento.
3. L'Admin imposta la password dal link ricevuto e da lì gestisce autonomamente
   utenti, clienti, progetti, ecc. (vedi [`GUIDA-UTENTE.md`](https://github.com/superkekko/geco-frontend/blob/main/GUIDA-UTENTE.md)).

### Lingua

- La lingua dell'interfaccia è per utente (`user.lang`, `it` o `en`, default `it`), scelta dal profilo.
- Ogni company ha un profilo: `it` (fatturazione elettronica XML SDI + PDF, P.IVA e PEC obbligatorie, solo EUR) oppure
  `en` (solo PDF, EUR o USD, P.IVA/PEC facoltative). Lo imposta un Admin o il SuperAdmin; le fatture già emesse
  mantengono lingua e valuta con cui sono state create.
- Le email sono nella lingua del destinatario: i template inglesi sono in `resources/mail-templates/en/`, quelli
  italiani nella radice della cartella.

## 8. Recupero password

Funziona così, e va tenuto presente in fase di installazione:

- Dalla pagina di login, **«Password dimenticata?»** apre una pagina in cui
  l'utente inserisce la propria email. Per non rivelare quali email esistono,
  l'app risponde sempre allo stesso modo.
- Se l'email appartiene a un utente attivo, riceve un link
  (`<APP_URL>/#/recupera-password/<token>`) **valido 24 ore**. Aprendolo sceglie
  la nuova password (minimo 8 caratteri, con maiuscola, minuscola, numero e
  carattere speciale).
- La stessa pagina è usata dal link di **primo accesso** dei nuovi utenti.
- Richiedere il reset chiude le sessioni aperte dell'utente. Completarlo azzera
  anche il contatore dei tentativi di login falliti.
- Se l'invio dell'email fallisce (SMTP giù), il job `send-pending-mail` riprova
  finché il link non scade, senza generare un nuovo token.
- Un utente **disattivato** (per esempio bloccato dopo troppi tentativi
  errati) non può usare il recupero password: un Admin deve prima riattivarlo
  da **Utenti** (campo *Attivo*).
- Senza SMTP nessuna email parte: in emergenza un Admin può impostare la
  password dell'utente dalla scheda **Utenti**.

## 9. Checklist per la produzione

Questa è la versione breve; la checklist completa di go-live è in `GO-LIVE.it.md`.

- [ ] `APP_ENV=production`
- [ ] `JWT_SECRET` nuovo e casuale
- [ ] `APP_URL` e `CORS_ORIGINS` uguali all'indirizzo reale del frontend
- [ ] HTTPS attivo su frontend e backend (in `public/.htaccess` c'è il redirect
      HTTP→HTTPS già pronto ma commentato: decommentalo se serve)
- [ ] Document root del backend = `public/`; `.env` fuori dalla portata del web
- [ ] `bin/seed-fake-data.php` non presente sul server di produzione
- [ ] Cron di sistema attivo e 5 job visibili nel pannello Cron
- [ ] SMTP configurato e provato con un recupero password reale
- [ ] Backup periodico del database **e** della cartella `data/upload`
- [ ] Nessun file di test o di debug raggiungibile via web

## 10. Aggiornare un'installazione esistente

1. Backup di database e cartella `data/upload`.
2. Sostituisci i file del backend (senza toccare `.env`, `data/`, `var/`) e
   lancia `composer install --no-dev --optimize-autoloader`.
3. Le modifiche al database vengono applicate **in automatico** al primo accesso
   dopo l'aggiornamento (`sql/migrations/`, registrate nella tabella
   `schema_migrations`). Puoi anche lanciarle a mano con `php bin/migrate.php`
   (`--status` elenca applicate e mancanti) oppure disattivare l'esecuzione
   automatica con `AUTO_MIGRATE=0` nel `.env`. Se una migrazione fallisce le
   richieste ricevono un `503` chiaro e i dettagli sono in `var/log`: risolvi la
   causa e riprova.
4. Sostituisci i file del frontend. Il tuo `js/config.js` non è versionato (nel repository c'è solo `js/config.js.example`): non viene sovrascritto da un aggiornamento via git, ma se sostituisci la cartella a mano conservalo. Se gli utenti vedono ancora la versione
   vecchia, svuota la cache del browser (Ctrl+F5).
5. Se hai attivato `APP_ENV=production` e cambiato le dipendenze, svuota
   `var/cache`.

## 11. Solo per sviluppo/test

`bin/seed-fake-data.php` genera una company con dati fittizi. **Cancella i dati
di test esistenti** (preserva sempre gli account SuperAdmin) e si rifiuta di
girare se `APP_ENV` non è `development`. Dettagli in `SEED-DATA.it.md`.

```
php bin/seed-fake-data.php --size=demo --yes             # company italiana (default, --lang=it)
php bin/seed-fake-data.php --size=demo --lang=en --yes   # company inglese (USD, solo fatture PDF)
```

`--lang` imposta il profilo della company (`company.lingua`) e la lingua dei dati
fittizi. Gli utenti creati hanno la stessa lingua (`user.lang`), che è quella
usata per le email che ricevono; ogni utente può cambiarla dal proprio profilo.

## 12. Problemi frequenti

| Sintomo | Causa probabile |
|---------|-----------------|
| Il frontend mostra errori di rete / CORS | `CORS_ORIGINS` non identico all'indirizzo del frontend (http/https, porta, `www`). |
| I link nelle email non aprono la pagina giusta | `APP_URL` non punta al frontend. |
| Le email non partono | `MAIL_HOST` vuoto o credenziali SMTP errate: guarda `var/log/app-AAAA-MM-GG.log` (un file al giorno, ultimi 14 giorni conservati). |
| «Sessione scaduta» in continuazione | `JWT_SECRET` cambiato di recente, oppure orologio del server sfasato. |
| Upload di allegati fallisce | `data/upload` non scrivibile, oppure file più grande di `MAX_UPLOAD_MB` / `upload_max_filesize` di PHP. |
| I job non partono | Voce di cron mancante, oppure job disabilitato dal pannello Cron. |
| Ogni richiesta risponde 404 | `mod_rewrite` non attivo o `AllowOverride` che blocca il `.htaccess`. |
| Nessuna festività nei timesheet | Il server non raggiunge `date.nager.at` o `allow_url_fopen` è disattivato. |
