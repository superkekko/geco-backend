[🇬🇧 English](DEVELOPMENT.md) · 🇮🇹 Italiano

# GECO — Guida allo sviluppo e alla manutenzione

Documento per chi deve modificare o estendere GECO. Per installare l'applicazione
vedi [`INSTALL.it.md`](INSTALL.it.md).

## 1. Panoramica

GECO è un'applicazione multi-azienda (multi-tenant) per gestire clienti,
preventivi, progetti, task, issue, timesheet, pianificazione e fatture. È
divisa in due progetti indipendenti che dialogano solo via API REST/JSON:

```
Browser ──► geco-fe (file statici, Vue 3)
   │
   └─ fetch + JWT ──► geco-be  public/index.php (Slim 4)
                         │  Middleware: CORS → JSON body → JWT
                         ▼
                      Controller  (permessi, validazione, HTTP)
                         ▼
                      Service     (logica di business, query MeekroDB)
                         ▼
                      MySQL / MariaDB
```

| | Backend `geco-be` | Frontend `geco-fe` |
|---|---|---|
| Linguaggio | PHP 8.2+, `declare(strict_types=1)` | JavaScript ES modules |
| Framework | Slim 4, PHP-DI, MeekroDB, firebase/php-jwt, Monolog | Vue 3 (Options API con `setup()`), Vue Router 4 |
| Stile/UI | — | Tailwind via CDN, componenti in `js/components` |
| Build | `composer install` | nessuna |

## 2. Struttura delle cartelle

**Backend**

| Percorso | Contenuto |
|----------|-----------|
| `public/index.php` | Unico punto d'ingresso HTTP; `.htaccess` inoltra tutto qui |
| `config/dependencies.php` | Container DI: impostazioni (`settings`), logger, connessione DB, servizi, controller |
| `config/routes.php` | **Tutte** le rotte API |
| `config/middleware.php` | Stack dei middleware e gestione errori |
| `src/Controllers` | Uno per modulo; estendono `BaseController` |
| `src/Services` | Logica di business, una classe per dominio |
| `src/Middleware` | `CorsMiddleware`, `LocaleMiddleware`, `JsonBodyParserMiddleware`, `JwtMiddleware`, `JsonErrorHandler` |
| `src/Mail`, `src/Support` | Client SMTP; utilità (`CronExpression`, `I18n`) |
| `bin/` | Script da riga di comando: `cron-master.php` e job, seed |
| `sql/` | `00-fresh-install.sql` (schema completo) e `migrations/` (aggiornamenti per i database esistenti) |
| `resources/mail-templates` | Template HTML delle email (italiano nella radice, inglese in `en/`) |
| `resources/lang/en.php` | Catalogo di traduzione italiano → inglese dei messaggi in uscita |
| `tests/` | `tests/security` (end-to-end, serve un DB di prova) e `tests/i18n` (traduttore, senza DB) |
| `vendor-extra/` | Librerie copiate a mano (non da Composer): `dompdf` (PDF fatture), `fatturapa` (XML fattura elettronica), `fakerphp` (dati finti) |
| `data/upload`, `var/log`, `var/cache` | Allegati, log, cache del container (non versionati) |

**Frontend**

| Percorso | Contenuto |
|----------|-----------|
| `index.html` | Carica Tailwind, importmap (Vue/Vue Router da unpkg), `js/app.js` |
| `js/config.js` | `API_BASE_URL` |
| `js/router.js` | Rotte; `meta.public` marca le pagine senza login |
| `js/auth/authStore.js` | Sessione (token in `localStorage`), login, recupero password, refresh |
| `js/api/*.js` | Un client per modulo; `http.js` gestisce token, errori e retry su 401 |
| `js/views/<modulo>/` | Elenco (`*ListView`), dettaglio (`*DetailView`), modali (`*FormModal`) |
| `js/components/` | `DataTable`, `Modal`, `ConfirmDialog`, `SearchInput`, `PaginationBar`, `StatusBadge`, `FileList`, `NoteList`, `WatcherList`, `NumericInput`, `NotificationBell`, grafici dashboard |
| `js/layout/AppShell.js` | Sidebar, topbar, menu con visibilità per ruolo |
| `js/utils` | `format.js`, `roles.js`, `usePaginatedList.js` |

## 3. Come funziona il backend

### Ciclo di una richiesta

1. `JwtMiddleware` (solo sul gruppo di rotte protetto) valida l'header
   `Authorization: Bearer …` e mette nella request l'attributo `current_user`,
   letto dai controller con `$this->currentUser($request)`.
2. Il controller controlla i permessi, valida l'input e chiama un service.
3. Il service esegue le query e restituisce dati o un array `['success' => …]`.
4. Il controller risponde con gli helper di `BaseController`: `ok`, `created`,
   `noContent`, `badRequest`, `unauthorized`, `forbidden`, `notFound`.

Gli errori sono sempre JSON: `{ "error": "messaggio" }`, più
`"validation": [...]` per gli errori di validazione. Il frontend legge
`error` per mostrare il messaggio.

### Autenticazione

- `POST /api/auth/login` restituisce `access_token` (8 ore), `refresh_token`
  (7 giorni) e i dati dell'utente. Il frontend, su un 401, chiama
  `POST /api/auth/refresh` e ripete la richiesta una sola volta.
- **Il payload del JWT contiene gruppo e company dell'utente**: se cambi i ruoli
  di un utente, la modifica ha effetto solo quando il token viene rinnovato
  (al massimo dopo la durata dell'access token) o al nuovo login.
- Dopo `MAX_FAILED_ATTEMPTS` password errate l'account passa a `valid = 0`.
- **Recupero password**: `POST /api/auth/forgot-password` (body `{email}`)
  genera un token in `user.token_reset` valido 24 ore e spedisce il link;
  `POST /api/auth/reset-password` (body `{token, password, password_confirm}`)
  lo consuma. `user.reset_password` vale `1` per un reset richiesto dall'utente e
  `2` per il primo accesso di un utente appena creato; in entrambi i casi il link
  porta alla stessa pagina del frontend (`/#/recupera-password/:token`).
  `AuthController::validatePasswordStrength` e `PASSWORD_RULES` in
  `ResetPasswordView.js`/`ProfileView.js` devono restare allineati.

### Multi-tenancy e autorizzazioni

Ogni dato appartiene a una company (`company_id`) e **ogni query deve filtrare
per `company_id`**. Le autorizzazioni hanno due livelli, entrambi in
`AccessService`:

1. **Permessi di azione** — `canDo($user, 'client-add')`. La mappa ruolo →
   permessi è `$rolePermissions`. `Admin` e `SuperAdmin` hanno il jolly `*`.
   Esistono solo permessi di scrittura/azione più `company-read` e `user-view`.
2. **Perimetro dei dati** — `canAccessResource($user, $id, 'client')` e
   `getAccessibleIds(...)` decidono *quali record* l'utente vede (per esempio un
   Project Manager vede i progetti in cui è coinvolto). **La lettura dei dati è
   governata da qui, non dai permessi.**

Il ruolo `SuperAdmin` non vede mai i dati interni delle company: gestisce le
company, i loro abbonamenti e le fatture SaaS (`company_id = 0`).

### Convenzione degli aggiornamenti con `action`

Molte risorse hanno un solo `PUT /risorsa/{id}` che, in base al campo `action`
del body, esegue operazioni diverse (modifica dati, cambio stato, aggiunta di
una nota, aggiunta di un contatto…). Il controller smista con un `match`. Prima
di aggiungere o togliere un'azione verifica in `fe/js/api/<modulo>.js` quali
valori il frontend invia.

### Job pianificati

`bin/cron-master.php` gira ogni minuto dal cron di sistema, legge la tabella
`cron` e lancia i job il cui campo `time_esecuzione` combacia col minuto
corrente. `CronExpression` supporta solo `*`, valori esatti, liste (`1,2,5`) e
passi (`*/5`): **non** gli intervalli (`1-5`).

Il registro `CronService::jobRegistry()` collega ogni `job_key` al codice da
eseguire; il pannello Cron del SuperAdmin permette di abilitare/disabilitare un
job, cambiarne l'orario e lanciarlo subito.

### Email e notifiche

- `MailService` invia le email transazionali con i template di
  `resources/mail-templates`. Con SMTP non configurato salta l'invio e logga.
- Le notifiche in-app sono righe della tabella `events` create con
  `EventService::addEvent()`; il digest email le raggruppa per utente.

### Lingue (i18n)

- La lingua dell'interfaccia è per utente (`user.lang`, `it|en`, default `it`). Ogni company ha un profilo: `it` (XML SDI +
  PDF, P.IVA/PEC obbligatorie, solo EUR) oppure `en` (solo PDF, EUR/USD, P.IVA/PEC facoltative); ogni fattura conserva
  lingua e valuta con cui è stata emessa.
- **I testi sorgente restano in italiano.** `Geco\Support\I18n` traduce i messaggi in uscita con il catalogo
  `resources/lang/en.php`, che ha due sezioni: `exact` (testo identico → traduzione) e `templates` (testi con segnaposto
  `{nome}`, validi anche per stringhe già interpolate). Un testo senza voce in catalogo esce invariato.
- **Lingua della risposta**: header `Accept-Language` (lo invia sempre il frontend, anche prima del login; lo legge
  `LocaleMiddleware`), altrimenti `user.lang` del JWT (`JwtMiddleware`), altrimenti `it`.
- **Cosa si traduce**: solo i valori delle chiavi JSON `error`, `message`, `validation`, `errors`, `warnings`,
  `ultimo_esito`, `summary` (`I18n::translatePayload`). I dati degli utenti (nomi, descrizioni, note) non si traducono mai.
- **Notifiche**: tradotte al momento della lettura, non alla creazione. **Email**: nella lingua del destinatario
  (`user.lang`), con i template di `resources/mail-templates/en/` (quelli italiani sono nella radice). Il **digest cron**
  usa `I18n::using($lang, fn)` con la lingua di ciascun destinatario.
- I **valori salvati** (stati, tipi di documento…) restano in italiano nel database: li traduce solo il frontend, per la
  visualizzazione.

## 4. Come funziona il frontend

- **Rotte**: tutte in `js/router.js`, con caricamento pigro (`() => import(...)`).
  Le rotte con `meta.public: true` non richiedono login e sono mostrate a pagina
  intera, senza sidebar (`js/app.js`).
- **Chiamate API**: sempre tramite `js/api/*.js` → `http.js`, mai `fetch`
  diretto dalle viste. Le uniche eccezioni sono le chiamate pubbliche in
  `authStore.js` (login, refresh, recupero password), che non hanno un token da
  allegare.
- **Elenchi**: `DataTable` + `SearchInput` + `PaginationBar` + il composable
  `usePaginatedList`.
- **Visibilità per ruolo**: l'elenco del menu è in `js/layout/AppShell.js`
  (campo `roles`). È solo *presentazione*: la sicurezza reale è nel backend, ma
  le due liste vanno tenute coerenti a mano.

## 5. Ricette

### Aggiungere un endpoint

1. Scrivi il metodo nel service (`src/Services/…`) e, se serve, il controller.
2. Registra la rotta in `config/routes.php` (nel gruppo protetto se richiede
   login).
3. Nel controller: `canDo()` per i permessi di azione e `canAccessResource()`
   per il singolo record.
4. Aggiungi il metodo al client `js/api/<modulo>.js` **e usalo**: un endpoint
   senza chiamante è codice morto.

### Aggiungere una pagina

Crea la vista in `js/views/<modulo>/`, aggiungi la rotta in `router.js` e, se
serve, la voce di menu in `AppShell.js` (con `roles`).

### Aggiungere un permesso o un ruolo

Aggiungi il nome in `$rolePermissions` (`AccessService`) e **controllalo davvero**
con `canDo()` da qualche parte: un permesso assegnato e mai controllato non fa
nulla. Aggiorna anche `USER_ROLES` in `js/api/users.js` e le liste `roles` di
`AppShell.js` e `js/utils/roles.js`.

### Modificare lo schema del database

Le modifiche allo schema passano dalle migrazioni (`src/Support/Migrator.php`). Per ogni modifica:

1. Aggiungi un file `sql/migrations/NNNN_descrizione.sql` (numero successivo,
   applicati in ordine), **idempotente** (`ADD COLUMN IF NOT EXISTS`,
   `ADD KEY IF NOT EXISTS`, `CREATE TABLE IF NOT EXISTS`, `INSERT IGNORE`). Le
   istruzioni terminano con `;` a fine riga; i commenti `--` sono ammessi. Gli
   errori «esiste già» vengono ignorati.
2. Riporta la stessa modifica in `sql/00-fresh-install.sql` **e** aggiungi il nome
   della migrazione all'elenco `INSERT IGNORE INTO schema_migrations` in fondo,
   così le nuove installazioni partono già aggiornate.
3. Le installazioni esistenti la ricevono al primo accesso dopo l'aggiornamento
   (o con `php bin/migrate.php`). Aggiungi un controllo a
   `tests/migrations/test_migrations.php` se la migrazione sposta dati.
4. Citala nelle note di rilascio.

### Aggiungere un job cron

1. Scrivi la logica in un service.
2. Aggiungi una voce in `CronService::jobRegistry()` e il testo del riepilogo
   nel `match` degli esiti.
3. Registra il job in tabella: `INSERT` in `00-fresh-install.sql` **e** nello
   script di upgrade.
4. Aggiorna la tabella dei job in `INSTALL.it.md`.

### Aggiungere un'email

Aggiungi il template in `resources/mail-templates` (e la versione inglese in
`resources/mail-templates/en/`), un metodo in `MailService` (usa `render()` e
`dispatch()`) e chiamalo dal service interessato senza far fallire l'operazione
principale se l'invio non riesce.

### Aggiungere un messaggio tradotto

Scrivi il testo **in italiano** nel codice, poi aggiungilo a `resources/lang/en.php`: in `exact` se è fisso, in
`templates` se contiene valori variabili (segnaposto `{nome}`). Nel codice usa `I18n::t('Testo {n}', ['n' => $n])`
quando il testo non passa da una chiave JSON già tradotta (vedi sopra). Verifica con `php tests/i18n/test_i18n.php`.

### Aggiungere una lingua

1. Crea `resources/lang/<xx>.php` con la stessa struttura di `en.php`.
2. Aggiungi `<xx>` a `I18n::SUPPORTED` (`src/Support/I18n.php`).
3. Crea `resources/mail-templates/<xx>/` con i template tradotti.
4. Aggiungi il file di lingua nel frontend (`js/i18n/locales/<xx>.js`) e registralo.
5. Estendi `tests/i18n/test_i18n.php` e i controlli end-to-end in `tests/security`.

## 6. Convenzioni

- Commenti in italiano. Spiegano **perché**, non cosa fa la riga. Non citare
  vecchie versioni dell'app o file che non esistono più.
- Niente codice commentato e niente `TODO` lasciati nel codice: apri un task
  (per esempio nel TaskBoard) e togli il commento.
- PHP: `declare(strict_types=1)`, indentazione a 4 spazi, niente tab.
- Ogni endpoint, metodo di service, permesso e tabella deve avere un chiamante.

### Cercare codice morto

Prima di ogni rilascio conviene ripetere questi controlli:

```
# metodi PHP definiti ma mai richiamati (ricerca per nome)
grep -rn "function nomeMetodo" src && grep -rn "nomeMetodo" src config bin

# rotte senza chiamante nel frontend: confronta config/routes.php
# con le chiamate http.* in fe/js/api/

# file JS non importati da nessuno
grep -rn "nomeFile" fe/js fe/index.html

# controllo sintassi
for f in $(find src config bin public -name '*.php'); do php -l "$f"; done
for f in $(find js -name '*.js'); do node --check "$f"; done
```

## 7. Punti deboli noti e migliorie consigliate

| Tema | Situazione | Suggerimento |
|------|-----------|--------------|
| Test automatici | Esistono i test end-to-end di sicurezza (`tests/security`) e quelli del traduttore (`tests/i18n`); mancano gli unit test PHPUnit | Partire da `AccessService`, `CronExpression`, `AuthService` |
| Dipendenza inutilizzata | `respect/validation` è in `composer.json` ma non è usata | `composer remove respect/validation` |
| Frontend da CDN | Vue e Vue Router arrivano da `unpkg.com` con versione flottante (`vue@3`) e Tailwind dal CDN di sviluppo | Bloccare le versioni (es. `vue@3.5.x`) o copiare i file in locale; per Tailwind valutare una build |
| Permessi nel JWT | Ruolo e company sono nel token | Accettabile con token da 8 ore; ridurre la durata se serve revoca più rapida |
| Cron | Niente intervalli (`1-5`) | Estendere `CronExpression` se servono |
| Ruoli duplicati | Le liste ruolo/menu sono in `AccessService`, `AppShell.js` e `roles.js` | Esporre i permessi dell'utente dall'API e usarli nel frontend |

## 8. Sicurezza: cose da non dimenticare

- `.env` non va mai in un archivio o in git; contiene `JWT_SECRET` e le
  credenziali. Se è finito in un archivio condiviso, cambia il secret e le
  password.
- Non lasciare sul server file di prova o di diagnostica dentro `public/`: sono
  raggiungibili da chiunque.
- `bin/seed-fake-data.php` è distruttivo: non deve esistere in produzione.
- Le query passano da MeekroDB con segnaposto (`%s`, `%i`, `%ls`): non
  concatenare mai input dell'utente dentro una stringa SQL.
