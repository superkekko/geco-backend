[🇬🇧 English](SECURITY-AUDIT.md) · 🇮🇹 Italiano

# GECO — Rapporto di audit di sicurezza pre-produzione

Data: 2-3 dicembre 2026 · Ambito: `geco-be` (PHP 8.2 / Slim 4 / MeekroDB) e `geco-fe` (Vue 3, nessuna build).
Metodo: lettura del codice (autenticazione, autorizzazioni, upload, servizi, frontend), ricerche mirate di pattern a rischio, lint PHP di tutti i file e una **suite di test end-to-end** (`tests/security/`, 124 controlli) eseguita contro il backend reale con un MariaDB di prova e dati demo, con due company e un SuperAdmin. **Non è stato possibile eseguire `composer audit`** dalla sessione di lavoro (Packagist non raggiungibile): lo esegue la CI di GitHub (vedi «Limiti dell'audit»).

## Esito in breve

Il codice era già in buona forma su SQL injection (tutte le query usano placeholder; le poche interpolazioni arrivano da whitelist interne), XSS (nessun `v-html`/`innerHTML` nel frontend), CORS (whitelist) e gestione password (bcrypt cost 12, reset con token casuale a 64 hex).

Il problema vero era l'**isolamento tra company**: più endpoint accettavano id numerici dal client senza verificare che appartenessero alla company dell'utente. Sono stati corretti. **Finché non applichi queste correzioni e le azioni manuali della sezione «Prima del go-live», non consiglio la messa in produzione con più company reali.**

| # | Gravità | Problema | Stato |
|---|---------|----------|-------|
| 1 | Critica | Un Admin poteva modificare/disattivare/eliminare/reimpostare la password di utenti di **altre company** (e dei SuperAdmin) via `PUT/DELETE /api/users/{id}` | Corretto |
| 2 | Critica | Un Admin poteva assegnare il ruolo `SuperAdmin` (a sé o ad altri), anche tramite import utenti | Corretto |
| 3 | Alta | `.env` con segreti reali, `var/log/app.log` e `data/upload/` presenti nell'archivio ricevuto | **Azione manuale** |
| 4 | Alta | `APP_ENV=development` e `APP_URL` col backend in `http://` (link di reset errati e non cifrati) | **Azione manuale** |
| 5 | Alta | Sotto-risorse per id senza controllo di appartenenza: note (task, issue, client, dipendenti, preventivi), persone di contatto, attività preventivo, righe fattura, righe e spese timesheet → lettura/modifica/cancellazione cross-company o cross-utente | Corretto |
| 6 | Alta | `DELETE` di task, issue, clienti, preventivi senza verifica di accesso alla risorsa (cross-company) | Corretto |
| 7 | Media | `JWT_SECRET` con fallback `change-me`: con segreto debole si possono forgiare token (anche SuperAdmin) | Corretto (blocco in produzione) |
| 8 | Media | `user.sede` (testo libero) finiva in URL e nome file di cache delle festività (path traversal in scrittura / SSRF limitata) | Corretto |
| 9 | Media | Refresh token salvati in chiaro nel DB | Corretto (SHA-256) |
| 10 | Media | Nessun header di sicurezza; redirect HTTPS commentato | Header aggiunti; HTTPS **azione manuale** |
| 11 | Media | Vue/Vue Router/Tailwind da CDN con versioni flottanti e senza SRI, con token di sessione in `localStorage` | Vue/Router ora locali e fissi; Tailwind fissato |
| 12 | Media | Blocco account permanente dopo 5 tentativi: chiunque conosca uno username può bloccarlo (DoS); nessun rate limit per IP | Corretto (blocco a tempo `LOCKOUT_MINUTES`, rate limit per IP su login e forgot-password; su installazioni esistenti eseguire `sql/upgrade-2026_12-sicurezza.sql`) |
| 13 | Bassa | Nessun return in `getEmployeeIds` per ruoli non-HR → errore 500 | Corretto |
| 14 | Bassa | Enumerazione utenti per tempo di risposta al login | Corretto |
| 15 | Bassa | Log con username/email; messaggio JWT verboso; `X-Forwarded-For` non validato | Corretto |
| 16 | Bassa | Nome file nell'header `Content-Disposition` non ripulito; mancava `nosniff` | Corretto |
| 17 | Bug | Dashboard: conteggi timesheet sempre 0 (`'year_month'` letterale, colonna reale `period`) | Corretto |
| 18 | Bassa | dompdf 1.2.1 (vecchio) in `vendor-extra/` | Raccomandazione |
| 19 | Alta | Creando task, issue, progetti, preventivi, fatture, pianificazioni o righe timesheet si poteva indicare l'id di un cliente/progetto/task di **un'altra company**; la fattura copiava l'anagrafica di quel cliente (fuga di dati) | Corretto |
| 20 | Critica | Ruolo **Human Resource**: `PUT /api/employees/{id}` con `action=user` modificava **qualsiasi utente di qualsiasi company** e ne cambiava il ruolo (anche in SuperAdmin); un dipendente poteva essere collegato a utenti di altre company, e il cambio stato ne attivava/disattivava l'account | Corretto |
| 21 | Media | Refresh token riutilizzabile entro il secondo successivo alla rotazione (`>=` al posto di `>`) | Corretto |
| 22 | Bassa | JWT malformato (es. `abc.def.ghi`) causava un 500 invece di un 401; creare cliente, issue o dipendente restituiva 500 (id stringa con `strict_types`) dopo aver già inserito il record; il seed non assegnava la password all'admin demo; destinatari email non validati nel mailer SMTP | Corretto |

## Dettaglio delle correzioni

### 1–2. Gestione utenti (`UserService`)
- `update()` e `delete()` ora cercano l'utente con `id = ? AND company_id = ?` (company dell'utente corrente). Prima la query non aveva filtro company.
- Un utente non-SuperAdmin non può gestire un SuperAdmin.
- Ruoli validati contro l'elenco noto; solo un SuperAdmin può assegnare `SuperAdmin`. Vale anche per l'import (che passa da `create()`).
- Cambio password o disattivazione di un utente chiudono le sue sessioni (refresh token).

### 5–6. Sotto-risorse e DELETE
- Note, persone di contatto e attività preventivo: i metodi `editNote/deleteNote/editPerson/deletePerson/editActivity/deleteActivity` ora richiedono l'id del genitore già autorizzato dal controller e filtrano `id = ? AND id_genitore = ?`.
- Righe fattura: query con `JOIN invoice` e `company_id` dell'utente.
- Timesheet: righe e spese devono appartenere al timesheet autorizzato (`entryBelongsTo` / `expenseBelongsTo`), anche per `timesh_detail_id` nel body.
- `DELETE` su task, issue, clienti, preventivi: aggiunto `canAccessResource` dopo il permesso.

### 7–9. Autenticazione
- In produzione `public/index.php` rifiuta l'avvio (500 generico, dettaglio nel log PHP) se `JWT_SECRET` è assente, `change-me` o < 32 caratteri.
- Refresh token salvati come SHA-256 (la colonna `varchar(250)` basta). **Effetto al deploy: le sessioni attive si chiudono e gli utenti devono rifare il login.**
- Dopo `resetPassword` tutte le sessioni dell'utente vengono chiuse.
- Login: `password_verify` fittizio quando l'utente non esiste (tempi uniformi).
- Log: al posto di username/email si registra `usr_id`; messaggio JWT generico.
- IP per `login_log`: se `X-Forwarded-For` non è un IP valido si usa `REMOTE_ADDR`.

### 19–20. Riferimenti e dipendenti
- Nuovo `AccessService::referencesInCompany()`: i campi `client_id`, `id_progetto`, `id_padre`, `id_task`, `id_project`, `project` devono puntare a record della stessa company, altrimenti 400 «Riferimento a un elemento non valido». Applicato a task, issue, progetti, preventivi, fatture (anche righe), pianificazioni, righe timesheet. Le query cliente di `InvoiceService` sono inoltre filtrate per company (difesa in profondità).
- `EmployeeService::updateLinkedUser()`: l'utente deve essere quello collegato **a quel dipendente** e della stessa company; i ruoli devono essere noti; `SuperAdmin` lo assegna solo un SuperAdmin e `Admin` solo Admin/SuperAdmin. Il collegamento `usr_id` di un dipendente richiede un utente della stessa company e non SuperAdmin. `changeStatus` agisce solo sull'utente della stessa company.
- Nota di comportamento: il ruolo Human Resource non può più assegnare `Admin`. Se serve, va concesso esplicitamente.

### 8, 13, 16, 17. Altro backend
- `HolidayService`: `sede` ridotta a codice paese a 2 lettere (`"Trento (IT)"` → `IT`, altrimenti `IT`); i risultati vuoti per errore di rete non vengono più salvati in cache per 30 giorni. Effetto collaterale utile: prima `"Trento (IT)"` non produceva mai festività.
- `AccessService::getEmployeeIds` ritorna `[]` per i ruoli senza accesso.
- `AuthService`: il refresh token ruotato non è più riutilizzabile (`token_expire > NOW()`); `JwtMiddleware` risponde 401 anche per token con payload non decodificabile; `addEvent` riceve sempre un `int`; `SmtpMailer` scarta destinatari non validi (niente iniezione di comandi SMTP); `bin/seed-fake-data.php` assegna la password all'admin demo.
- `FileController::download`: nome file ripulito, `filename*` UTF-8, `X-Content-Type-Options: nosniff`.
- `DashboardService`: `period = ?` e `LEFT(t.period, 4) = ?` al posto di `'year_month'` / `YEAR('year_month')`.

### 10–11. Header e frontend
- `geco-be/public/.htaccess`: nosniff, X-Frame-Options, Referrer-Policy, Permissions-Policy, `Cache-Control: no-store`, CSP `default-src 'none'`, HSTS (solo se la richiesta è HTTPS), `Options -Indexes`, file nascosti negati. Redirect HTTPS lasciato commentato con la nota sul reverse proxy.
- `geco-fe/.htaccess` (nuovo): nosniff, Referrer-Policy, Permissions-Policy, `frame-ancestors 'none'`, HSTS.
- `geco-fe/index.html`: Vue 3.5.46 e Vue Router 4.6.4 serviti da `js/vendor/` (con licenze), importmap locale; Tailwind fissato a 3.4.17.
- `.gitignore`: ora ignora anche `data/upload/*`.

## Prima del go-live (azioni manuali — non correggibili dal codice)

1. **Ruota subito** `JWT_SECRET` (`openssl rand -hex 32`) e la password del DB: il `.env` reale è transitato in un archivio. Cambia anche l'eventuale password SMTP. Dopo la rotazione del segreto JWT tutte le sessioni decadono (atteso).
2. Imposta `APP_ENV=production` (nasconde gli errori e attiva il livello di log Warning).
3. Imposta `APP_URL` all'URL **https del frontend** (non del backend) e configura `MAIL_*`: oggi senza SMTP nessuno riceve il link di reset.
4. DocumentRoot di Web Station = `geco-be/public` e `geco-fe`. Verifica da fuori che `https://…/.env`, `…/vendor/composer.json`, `…/var/log/app.log`, `…/data/` rispondano 403/404.
5. Non includere mai `.env`, `var/`, `data/upload/` nei pacchetti. Cancella `var/log/app.log` esistente: contiene username, email e path.
6. HTTPS ovunque (Cloudflare Tunnel o certificato Synology); poi abilita il redirect in `.htaccess` (variante `X-Forwarded-Proto` se dietro proxy). Se qualche header non compare, abilita `mod_headers` in Web Station.
7. Permessi file: `.env` 600 (leggibile solo dall'utente web), `var/` e `data/upload/` scrivibili solo dall'utente web (non 777: oggi `data/` e `data/upload/` sono 777 nell'archivio).
8. `CORS_ORIGINS` solo con l'origine https del frontend (già così).
9. Database: utente applicativo con soli privilegi DML sullo schema `geco` (niente `DROP/ALTER/FILE`), non raggiungibile da Internet. Backup automatici e prova di ripristino.
10. Tabella `user_session`: nessuna migrazione necessaria; le righe vecchie (token in chiaro) non corrispondono più e scadono da sole.
11. Dopo il deploy: prova con due company di test che un Admin dell'una non veda/modifichi nulla dell'altra (utenti, task, note, timesheet, file).

## Raccomandazioni (non applicate)

- **Rate limiting e blocco account — risolto.** Blocco a tempo (`user.locked_until`), 20 login falliti/IP in 15 min → 429, forgot-password 5/IP e 3/email/ora. Attenzione: dietro proxy/tunnel imposta `CLIENT_IP_HEADER`, altrimenti l'IP visto è sempre quello del proxy.
- **Access token da 8 h** con ruoli nel payload: un utente disattivato o declassato mantiene i vecchi privilegi fino a scadenza. Valuta 15–60 minuti (il refresh c'è già) oppure un controllo `valid` a ogni richiesta.
- **Token in `localStorage`**: leggibili da qualsiasi XSS. Oggi non ho trovato sink XSS, ma il rischio resta legato agli script di terze parti. Tailwind via CDN (`cdn.tailwindcss.com`) è pensato per sviluppo; per la produzione conviene una build Tailwind locale e poi una CSP restrittiva. Con le attuali template stringhe Vue servirebbe `'unsafe-eval'` (compilatore runtime) e `'unsafe-inline'`, quindi la CSP ora darebbe poca protezione: per questo non l'ho attivata.
- **Token di reset** salvato in chiaro (24 h, monouso): serve in chiaro perché `send-pending-mail` può rispedire il link. Accettabile; alternativa: rigenerarlo a ogni rinvio e salvare l'hash.
- **Upload** — blocklist e controllo del contenuto: risolti (vedi «Aggiornamento: upload e log»). Resta assente una scansione antivirus.
- **Upload massimo e body**: verifica `upload_max_filesize`/`post_max_size` PHP coerenti con `MAX_UPLOAD_MB`.
- **dompdf 1.2.1** (`vendor-extra/`): vecchio; aggiorna alla 3.x. `isRemoteEnabled` è già `false` (corretto).
- **Dipendenze Composer**: eseguire `composer audit` dove la rete lo consente e aggiornare periodicamente. Versioni nel lock: slim 4.15.2, slim/psr7 1.8.0, firebase/php-jwt 7.1.0, monolog 3.10.0, php-di 7.1.1, meekrodb 3.1.5, respect/validation 2.4.12.
- **Log** — rotazione risolta; resta da verificare che `var/log` non sia esposto dal web server.
- **Test automatici**: `tests/security/` (vedi README) e il workflow `.github/workflows/ci.yml` li eseguono a ogni push insieme a lint PHP e `composer audit`. Ogni nuovo endpoint che riceve id dal client dovrebbe avere un caso di test «utente di un'altra company».

## Limiti dell'audit

- Le correzioni sono verificate con una suite end-to-end (107 controlli) su MariaDB 10.11, PHP 8.2 e dati demo, in modalità `development`; la guardia sul segreto JWT è stata provata anche in `production`. Non è stato provato un giro completo da browser col frontend, né l'invio reale delle email.
- `composer audit` non eseguibile dalla sessione (Packagist non raggiungibile): lo esegue la CI di GitHub. Se segnala vulnerabilità, vanno aggiornate le librerie indicate.
- Letti per intero o in gran parte: autenticazione, middleware, `AccessService`, `UserService`, `EmployeeService`, `FileController/Service`, controller principali, rotte, `ScheduleService`, `ExportService` (query), `SmtpMailer`, frontend (client HTTP, store, ricerca sink). **Non approfonditi**: `CronService` (nessuna esecuzione di comandi esterni trovata), `InvoiceXmlService`, `ProjectService`/`TimesheetService` oltre ai punti citati, e il codice in `vendor-extra/` (a parte la versione di dompdf).
- Nessun test di penetrazione dinamico, nessuna verifica della configurazione reale di Synology/Cloudflare.

## File modificati

Backend: `public/index.php`, `public/.htaccess`, `.gitignore`, `data/upload/.gitkeep`, `SECURITY-AUDIT.md`, `tests/security/*`, `.github/*`, `bin/seed-fake-data.php`, `src/Mail/SmtpMailer.php`;
`src/Controllers/{Auth,Client,Employee,File,Issue,Quotation,Task,Timesheet}Controller.php`;
`src/Middleware/JwtMiddleware.php`;
`src/Services/{Access,Auth,Client,Dashboard,Employee,Holiday,Invoice,Issue,Quotation,Task,Timesheet,User}Service.php`.
Frontend: `index.html`, `.htaccess`, `js/vendor/*` (nuovi).

## Aggiornamento: upload e log

- **Upload**: rifiutati i file con estensioni eseguibili/script (anche come estensione intermedia, es. `fattura.php.pdf`), i file con contenuto eseguibile (Windows/Linux/macOS) qualunque sia il nome, e pdf/png/jpg/gif/docx/xlsx/pptx/zip la cui firma non corrisponde all'estensione. I file restano comunque fuori dalla cartella web e vengono scaricati solo come allegato.
- **Log**: rotazione giornaliera (`var/log/app-AAAA-MM-GG.log`), ultimi 14 giorni, permessi 0640. Il vecchio `app.log` può essere cancellato.

## Aggiornamento: registro delle azioni sensibili

Nuova tabella `audit_log` (in `sql/upgrade-2026_12-sicurezza.sql`) e endpoint `GET /api/audit-log` (Admin: propria company; SuperAdmin: tutte). Registra accessi, reset password, gestione utenti/ruoli/company, eliminazioni, upload, export/import e cron con utente, IP ed esito (anche i rifiuti 403). Mai password, token o valori dei campi. Conservazione `AUDIT_RETENTION_DAYS` (default 365). Checklist operativa: `GO-LIVE.md`.
