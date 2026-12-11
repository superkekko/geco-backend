[🇬🇧 English](SEED-DATA.md) · 🇮🇹 Italiano

# GECO — Dati fittizi per demo/test (`seed-fake-data.php`)

Genera una company completa con dati realistici (utenti, dipendenti,
clienti, preventivi, progetti, task, issue, fatture) per provare l'app
senza dover inserire tutto a mano. Pensato solo per sviluppo/test — vedi
gli avvisi più sotto.

## Uso

```
cd geco-be
php bin/seed-fake-data.php --size=demo --yes
```

- `--size` — `demo` (default), `small` o `medium`. Più grande = più righe
  generate in ogni tabella (utenti, clienti, progetti, task...).
- `--yes` — obbligatorio. Senza, lo script si ferma e basta, senza
  cancellare nulla: è la rete di sicurezza contro un lancio per sbaglio.
- `--lang` — `it` (default) o `en`. Con `en` la company demo ha il profilo inglese
  (USD, solo PDF, niente P.IVA/PEC), nomi e indirizzi vengono dal locale USA di
  Faker, i testi liberi (preventivi, righe fattura) sono in inglese e la lingua
  dell'interfaccia degli utenti è l'inglese. Stati e tipologie (`Aperto`, `Da fare`...)
  restano i valori italiani salvati nel DB: l'interfaccia li traduce in visualizzazione.
  Esempio: `php bin/seed-fake-data.php --size=demo --lang=en --yes`

Se lo lanci senza argomenti aggiuntivi, o con una size non valida, stampa
l'elenco delle opzioni ammesse e si ferma.

## Cosa genera

Per ogni esecuzione, UNA company con dentro:

| Size     | Utenti | Dipendenti | Clienti | Preventivi | Progetti | Task | Issue | Fatture |
|----------|-------:|-----------:|--------:|-----------:|---------:|-----:|------:|--------:|
| demo     | 8      | 6          | 3       | 5          | 4        | 20   | 15    | 5       |
| small    | 15     | 12         | 8       | 15         | 10       | 80   | 60    | 15      |
| medium   | 25     | 20         | 15      | 30         | 20       | 200  | 150   | 30      |

Gli utenti sono distribuiti sui ruoli di business (Project Manager, Tech
Leader, Project Supervisor, Seller, Seller Supervisor, Accounting, Human
Resource, User), uno di ognuno a rotazione. Un dipendente su tre risulta
collegato a un utente esistente, come capita nella realtà. Le fatture:
circa i due terzi vengono generate già confermate, le restanti lasciate in
bozza (utile anche per provare il blocco modifica sulle fatture
confermate).

Include anche la prima fattura di abbonamento SaaS della company (generata
automaticamente da `CompanyService::create()`, come per una company vera).

## Password

**Tutti** gli utenti generati (incluso l'Admin della company) hanno la
stessa password fissa:

```
Demo1234!
```

Lo username dell'Admin viene stampato a fine esecuzione (es.
`admin-demo`), così come per tutti gli altri (`u-demo-1`, `u-demo-2`, ...
nell'ordine in cui compaiono i ruoli elencati sopra — il primo generato è
sempre Project Manager, poi Tech Leader, e così via a rotazione). Se ti
serve sapere lo username di un ruolo specifico senza contare a mano:

```sql
SELECT usr_id, name, gruppo FROM user WHERE company_id = (SELECT MAX(id) FROM company);
```

## ⚠️ Cosa cancella

Lo script **cancella prima di rigenerare**: company, utenti (tranne gli
account SuperAdmin), clienti, dipendenti, progetti, task, issue, preventivi,
fatture e le rispettive tabelle collegate (note, dettagli, watcher,
timesheet, schedule...). Ogni volta che lo lanci riparti da zero, non si
accumula.

**Mai toccati**: gli account **SuperAdmin** (identità della piattaforma,
non dati di test) e la tabella **`cron`** (configurazione, non dati di
test).

## ⚠️ Solo sviluppo/test

Lo script si rifiuta di partire se `APP_ENV` nel `.env` non è
`development` — non deve mai girare, e non dovrebbe proprio essere
presente, in un ambiente di produzione. Rimuovilo (o escludilo dal
pacchetto di release) prima di un deploy live.

## Risoluzione problemi

**`PHP Parse error: syntax error, unexpected '|', expecting variable`**
(o errori simili di sintassi non riconosciuta) — il `php` che stai usando
da riga di comando è più vecchio di quello richiesto (8.2+, vedi
`composer.json`). Capita spesso quando il PHP-FPM del webserver e il `php`
di sistema invocato da terminale sono due installazioni diverse (comune su
Synology). Verifica con:

```
php -v
```

Se è sotto la 8.2, usa il path completo alla versione giusta, es.:

```
/usr/local/bin/php8.2 bin/seed-fake-data.php --size=demo --yes
```

**Si ferma su un `Errore durante 'creazione company'` o simili** — di
solito è un problema di schema del database non aggiornato: vedi
`INSTALL.md` e assicurati di aver applicato `sql/00-fresh-install.sql` (o,
se il DB esisteva già da prima, le singole migration `sql/2026_07_*.sql`
elencate lì) — in particolare quelle su `company` (colonne fiscali) e
`user` (`passwd_hash`), le più probabili se non sono mai state applicate.

**Si ferma su un `Rifiutato: APP_ENV non è 'development'`** — è voluto,
vedi sopra. Non forzarlo in produzione.
