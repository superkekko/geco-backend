-- ============================================================================
-- GECO — schema completo per una installazione NUOVA (fresh install).
--
-- Contiene tutte le tabelle dell'applicazione (client, company, employee,
-- invoice, project, task, issue, quotation, user, cron, login_log, ecc.),
-- gli indici, gli AUTO_INCREMENT e la registrazione iniziale dei 5 job cron.
--
-- Da eseguire UNA SOLA VOLTA su un database vuoto, in ordine dall'alto in
-- basso. NON esiste un sistema di migrazioni: per aggiornare un database
-- già in produzione ogni modifica allo schema va applicata a mano
-- (ALTER TABLE) e riportata anche in questo file — vedi DEVELOPMENT.md.
--
-- Dopo questo script, il prossimo passo è bin/seed-first-superadmin.php
-- (vedi INSTALL.md).
-- ============================================================================

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8 */;
/*!50503 SET NAMES utf8mb4 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Struttura della tabella `client`
--

CREATE TABLE `client` (
  `id` int(11) NOT NULL,
  `intestazione` varchar(250) NOT NULL,
  `piva` varchar(250) NOT NULL,
  `cf` varchar(250) DEFAULT NULL,
  `sede` text NOT NULL,
  `telefono` varchar(250) DEFAULT NULL,
  `mail` varchar(250) DEFAULT NULL,
  `pec` varchar(250) NOT NULL,
  `dettagli` text DEFAULT NULL,
  `status` varchar(250) NOT NULL,
  `assegnatario` varchar(250) DEFAULT NULL,
  `supervisor` varchar(250) DEFAULT NULL,
  `company_id` int(11) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(250) NOT NULL,
  `utente_upd` varchar(250) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `client_note`
--

CREATE TABLE `client_note` (
  `id` int(11) NOT NULL,
  `id_client` int(11) NOT NULL,
  `nota` text DEFAULT NULL,
  `tipo_nota` varchar(255) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `client_person`
--

CREATE TABLE `client_person` (
  `id` int(11) NOT NULL,
  `client_id` int(11) NOT NULL,
  `nominativo` varchar(255) NOT NULL,
  `telefono` varchar(255) DEFAULT NULL,
  `mail` varchar(255) DEFAULT NULL,
  `posizione` varchar(255) DEFAULT NULL,
  `dettagli` text DEFAULT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `company`
--

CREATE TABLE `company` (
  `id` int(11) NOT NULL,
  `name` varchar(250) NOT NULL,
  `piva` varchar(250) NOT NULL,
  `cf` varchar(250) DEFAULT NULL,
  `pec` varchar(250) NOT NULL,
  `telefono` varchar(250) DEFAULT NULL,
  `sede` varchar(250) DEFAULT NULL,
  `nazione` varchar(250) DEFAULT NULL,
  `regime_fiscale` varchar(10) DEFAULT 'RF01' COMMENT 'Codice regime fiscale SDI (es. RF01 = ordinario, RF19 = forfettario)',
  `lingua` varchar(5) NOT NULL DEFAULT 'it' COMMENT 'Lingua/profilo della company: it = fatturazione elettronica SDI (XML + PDF), en = solo PDF in inglese',
  `valuta` varchar(3) DEFAULT 'EUR' COMMENT 'Codice valuta ISO 4217 (EUR, USD; le company it fatturano solo in EUR)',
  `iban` varchar(34) DEFAULT NULL COMMENT 'IBAN (o numero di conto per le company estere) per bonifico, riportato in fattura con metodo MP05',
  `bic` varchar(11) DEFAULT NULL COMMENT 'BIC/SWIFT della banca (facoltativo)',
  `banca` varchar(100) DEFAULT NULL COMMENT 'Nome della banca (facoltativo)',
  `tipo_pagamento` varchar(4) DEFAULT 'MP05' COMMENT 'Codice modalità di pagamento SDI di default (es. MP05 = bonifico)',
  `forecast_purge_day` tinyint(2) unsigned NOT NULL DEFAULT 10 COMMENT 'Giorno del mese (1-28) in cui il job purge-project-forecasts ripulisce i previsionali di progetto scaduti per questa company',
  `cassaprevidenziale` varchar(4) DEFAULT NULL COMMENT 'Codice tipo cassa previdenziale SDI (es. TC02 = INPS), NULL se non applicabile',
  `aliquotacassa` decimal(5,2) DEFAULT NULL COMMENT 'Percentuale cassa previdenziale (es. 4.00)',
  `ivacassa` decimal(5,2) DEFAULT NULL COMMENT 'Percentuale IVA applicata al contributo cassa',
  `reference_mail` varchar(250) NOT NULL,
  `reference_user` varchar(250) NOT NULL,
  `reference_name` varchar(250) NOT NULL,
  `stato` varchar(250) NOT NULL,
  `profile` varchar(250) DEFAULT NULL,
  `bill_type` varchar(250) DEFAULT NULL,
  `importo` decimal(14,4) NOT NULL,
  `sconto` decimal(14,4) NOT NULL,
  `spazio` decimal(14,4) NOT NULL,
  `seats` int(11) NOT NULL,
  `utente_ins` varchar(250) NOT NULL,
  `utente_upd` varchar(250) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `cron`
--

CREATE TABLE `cron` (
  `id` int(11) NOT NULL,
  `job_key` varchar(100) NOT NULL,
  `descrizione` varchar(250) NOT NULL,
  `time_esecuzione` varchar(100) DEFAULT NULL,
  `abilitato` tinyint(1) NOT NULL DEFAULT 1,
  `stato` varchar(20) NOT NULL DEFAULT 'idle',
  `ultima_esecuzione_start` timestamp NULL DEFAULT NULL,
  `ultima_esecuzione_end` timestamp NULL DEFAULT NULL,
  `ultimo_esito` text DEFAULT NULL,
  `esecuzione_singola` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `employee`
--

CREATE TABLE `employee` (
  `id` int(11) NOT NULL,
  `nominativo` varchar(250) NOT NULL,
  `piva` varchar(250) DEFAULT NULL,
  `cf` varchar(250) DEFAULT NULL,
  `indirizzo` text DEFAULT NULL,
  `telefono` varchar(250) DEFAULT NULL,
  `mail` varchar(250) DEFAULT NULL,
  `usr_id` varchar(250) DEFAULT NULL,
  `dettagli` text DEFAULT NULL,
  `status` varchar(250) NOT NULL,
  `data_inizio` date DEFAULT NULL,
  `data_fine` date DEFAULT NULL,
  `ral` decimal(14,4) DEFAULT NULL,
  `company_id` int(11) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(250) NOT NULL,
  `utente_upd` varchar(250) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `employee_note`
--

CREATE TABLE `employee_note` (
  `id` int(11) NOT NULL,
  `id_employee` int(11) NOT NULL,
  `nota` text DEFAULT NULL,
  `tipo_nota` varchar(255) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `events`
--

CREATE TABLE `events` (
  `id` int(11) NOT NULL,
  `type` varchar(255) NOT NULL,
  `id_mex` int(11) NOT NULL,
  `code` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `link` varchar(255) DEFAULT NULL,
  `delete` varchar(255) NOT NULL,
  `note` text NOT NULL,
  `sent_date` timestamp NULL DEFAULT NULL,
  `read_date` timestamp NULL DEFAULT NULL,
  `users` varchar(1000) DEFAULT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `files`
--

CREATE TABLE `files` (
  `id` int(11) NOT NULL,
  `name` varchar(250) NOT NULL,
  `mimetype` varchar(250) NOT NULL,
  `icontype` varchar(250) DEFAULT NULL,
  `dimension` decimal(14,4) NOT NULL,
  `reference` varchar(250) NOT NULL,
  `id_reference` varchar(250) NOT NULL,
  `ext_code` varchar(250) DEFAULT NULL,
  `upload_result` varchar(250) DEFAULT '0',
  `deleted` varchar(250) DEFAULT '0',
  `utente_ins` varchar(250) NOT NULL,
  `utente_upd` varchar(250) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `invoice`
--

CREATE TABLE `invoice` (
  `id` int(11) NOT NULL,
  `numero` varchar(250) NOT NULL,
  `descrizione` varchar(250) DEFAULT NULL,
  `for_intestazione` varchar(250) NOT NULL,
  `for_piva` varchar(250) NOT NULL,
  `for_cf` varchar(250) DEFAULT NULL,
  `for_sede` text NOT NULL,
  `for_telefono` varchar(250) NOT NULL,
  `for_mail` varchar(250) NOT NULL,
  `for_pec` varchar(250) NOT NULL,
  `for_cassaprevidenziale` varchar(250) DEFAULT NULL,
  `for_aliquotacassa` varchar(250) DEFAULT NULL,
  `for_ivacassa` varchar(250) DEFAULT NULL,
  `client_id` int(11) NOT NULL,
  `cli_intestazione` varchar(250) NOT NULL,
  `cli_piva` varchar(250) NOT NULL,
  `cli_cf` varchar(250) DEFAULT NULL,
  `cli_sede` text NOT NULL,
  `cli_telefono` varchar(250) DEFAULT NULL,
  `cli_mail` varchar(250) DEFAULT NULL,
  `cli_pec` varchar(250) NOT NULL,
  `tipo_doc` varchar(250) NOT NULL,
  `data_emissione` date NOT NULL,
  `data_scadenza` date NOT NULL,
  `cond_pagamento` varchar(250) NOT NULL,
  `lingua` varchar(5) DEFAULT NULL COMMENT 'Lingua di emissione (it|en), fissata alla creazione: non cambia se la company cambia profilo',
  `valuta` varchar(3) DEFAULT NULL COMMENT 'Valuta di emissione (EUR|USD), fissata alla creazione',
  `status` varchar(250) NOT NULL,
  `note` text DEFAULT NULL,
  `company_id` int(11) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(250) NOT NULL,
  `utente_upd` varchar(250) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `invoice_detail`
--

CREATE TABLE `invoice_detail` (
  `id` int(11) NOT NULL,
  `invoice_id` int(11) NOT NULL,
  `id_progetto` int(11) NOT NULL,
  `codice` varchar(250) DEFAULT NULL,
  `descrizione` text DEFAULT NULL,
  `quantita` decimal(14,4) DEFAULT NULL,
  `importo_unitario` decimal(14,4) DEFAULT NULL,
  `aliquota_iva` varchar(250) NOT NULL,
  `imponibile` decimal(14,4) NOT NULL,
  `imposta` decimal(14,4) NOT NULL,
  `sconto` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(250) NOT NULL,
  `utente_upd` varchar(250) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `issue`
--

CREATE TABLE `issue` (
  `id` int(11) NOT NULL,
  `codice` varchar(255) NOT NULL,
  `nome` varchar(255) NOT NULL,
  `dettagli` text DEFAULT NULL,
  `data_scadenza` date DEFAULT NULL,
  `data_completamento` date DEFAULT NULL,
  `stato` varchar(255) NOT NULL,
  `assegnatario` varchar(255) DEFAULT NULL,
  `id_padre` int(11) DEFAULT NULL,
  `id_task` int(11) DEFAULT NULL,
  `id_progetto` int(11) DEFAULT NULL,
  `id_sprint` int(11) DEFAULT NULL,
  `company_id` int(11) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `issue_note`
--

CREATE TABLE `issue_note` (
  `id` int(11) NOT NULL,
  `id_issue` int(11) NOT NULL,
  `nota` text DEFAULT NULL,
  `tipo_nota` varchar(255) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `login_log`
--

CREATE TABLE `login_log` (
  `id` int(11) NOT NULL,
  `usr_id` varchar(255) NOT NULL,
  `company_id` int(11) NOT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `browser` varchar(50) DEFAULT NULL,
  `os` varchar(50) DEFAULT NULL,
  `country` varchar(100) DEFAULT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `audit_log`
-- Registro delle azioni sensibili (chi, cosa, quando, da quale IP). Mai password/token.
-- Conservazione: AUDIT_RETENTION_DAYS (default 365 giorni).
--

CREATE TABLE `audit_log` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `tms` timestamp NOT NULL DEFAULT current_timestamp(),
  `company_id` int(11) DEFAULT NULL,
  `usr_id` varchar(250) DEFAULT NULL,
  `action` varchar(60) NOT NULL,
  `target` varchar(120) NOT NULL DEFAULT '',
  `detail` varchar(1000) NOT NULL DEFAULT '',
  `status` smallint(6) DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audit_company_tms` (`company_id`,`tms`),
  KEY `idx_audit_usr_tms` (`usr_id`,`tms`),
  KEY `idx_audit_tms` (`tms`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `login_attempt`
-- Tentativi falliti di login / richieste di reset password, per il rate limit per IP
-- (righe più vecchie di un giorno vengono cancellate in automatico).
--

CREATE TABLE `login_attempt` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` varchar(16) NOT NULL,
  `ip` varchar(45) NOT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_login_attempt_ip` (`kind`,`ip`,`tms_ins`),
  KEY `idx_login_attempt_subject` (`kind`,`subject`,`tms_ins`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `project`
--

CREATE TABLE `project` (
  `id` int(11) NOT NULL,
  `codice` varchar(255) NOT NULL,
  `nome` varchar(255) NOT NULL,
  `client_id` int(11) NOT NULL,
  `tipologia` varchar(255) DEFAULT NULL,
  `colore` varchar(255) NOT NULL,
  `stato` varchar(255) NOT NULL,
  `dettagli` text DEFAULT NULL,
  `data_apertura` date DEFAULT NULL,
  `data_chiusura` date DEFAULT NULL,
  `manager` varchar(255) DEFAULT NULL,
  `pmo` varchar(255) DEFAULT NULL,
  `venditore` varchar(255) DEFAULT NULL,
  `tecnico` varchar(255) DEFAULT NULL,
  `supervisor` varchar(255) DEFAULT NULL,
  `avanzamento` int(11) NOT NULL DEFAULT 0,
  `bc_ricavo` decimal(20,4) DEFAULT NULL,
  `bc_costo` decimal(20,4) DEFAULT NULL,
  `margine_ytd` decimal(20,4) DEFAULT NULL,
  `margine_ytg` decimal(20,4) DEFAULT NULL,
  `company_id` int(11) NOT NULL,
  `tms_ins` datetime NOT NULL DEFAULT current_timestamp(),
  `tms_upd` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `project_avanzamento`
--

CREATE TABLE `project_avanzamento` (
  `id` int(11) NOT NULL,
  `id_progetto` int(11) NOT NULL,
  `codice` varchar(255) DEFAULT NULL,
  `voce` varchar(255) DEFAULT NULL,
  `dettagli` text DEFAULT NULL,
  `tipologia` varchar(255) NOT NULL,
  `rapportino` int(1) NOT NULL DEFAULT 0,
  `id_invoice` int(11) DEFAULT NULL COMMENT 'fattura che ha generato la riga (tipologia fatture)',
  `data` date NOT NULL,
  `importo` decimal(20,4) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `project_note`
--

CREATE TABLE `project_note` (
  `id` int(11) NOT NULL,
  `id_project` int(11) NOT NULL,
  `nota` text DEFAULT NULL,
  `tipo_nota` varchar(255) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `quotation`
--

CREATE TABLE `quotation` (
  `id` int(11) NOT NULL,
  `client_id` int(11) NOT NULL,
  `codice` varchar(250) NOT NULL,
  `nome` varchar(250) NOT NULL,
  `dettagli` text DEFAULT NULL,
  `stato` varchar(250) NOT NULL,
  `importo` decimal(10,4) DEFAULT NULL,
  `affidabilita` decimal(10,4) DEFAULT NULL,
  `assegnatario` varchar(255) DEFAULT NULL,
  `data_chiusura` date DEFAULT NULL,
  `company_id` int(11) NOT NULL,
  `tms_ins` datetime NOT NULL DEFAULT current_timestamp(),
  `tms_upd` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `quotation_activity`
--

CREATE TABLE `quotation_activity` (
  `id` int(11) NOT NULL,
  `id_quotation` int(11) NOT NULL,
  `descrizione` text DEFAULT NULL,
  `data_scadenza` date DEFAULT NULL,
  `completata` int(1) NOT NULL DEFAULT 0,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `quotation_note`
--

CREATE TABLE `quotation_note` (
  `id` int(11) NOT NULL,
  `id_quotation` int(11) NOT NULL,
  `nota` text DEFAULT NULL,
  `tipo_nota` varchar(255) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `schedule`
--

CREATE TABLE `schedule` (
  `id` int(11) NOT NULL,
  `resource` varchar(255) NOT NULL,
  `scheduler` varchar(255) NOT NULL,
  `data_inizio` date NOT NULL,
  `data_fine` date NOT NULL,
  `project` varchar(255) NOT NULL,
  `company_id` int(11) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `sprint`
--

CREATE TABLE `sprint` (
  `id` int(11) NOT NULL,
  `codice` varchar(255) NOT NULL,
  `nome` varchar(255) NOT NULL,
  `id_progetto` int(11) NOT NULL,
  `data_chiusura` date DEFAULT NULL,
  `stato` varchar(255) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `system_variables`
--

CREATE TABLE `system_variables` (
  `id` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `value` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `task`
--

CREATE TABLE `task` (
  `id` int(11) NOT NULL,
  `codice` varchar(255) NOT NULL,
  `nome` varchar(255) NOT NULL,
  `dettagli` text DEFAULT NULL,
  `stato` varchar(255) NOT NULL,
  `assegnatario` varchar(255) DEFAULT NULL,
  `data_inizio` date DEFAULT NULL,
  `data_fine` date DEFAULT NULL,
  `data_completamento` date DEFAULT NULL,
  `avanzamento` int(11) DEFAULT NULL,
  `aperto` int(1) NOT NULL DEFAULT 1,
  `id_padre` int(11) NOT NULL DEFAULT 0,
  `is_padre` int(11) NOT NULL DEFAULT 0,
  `id_progetto` int(11) DEFAULT NULL,
  `id_sprint` int(11) DEFAULT NULL,
  `milestone` int(1) DEFAULT NULL,
  `depend` int(11) DEFAULT NULL,
  `company_id` int(11) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `task_note`
--

CREATE TABLE `task_note` (
  `id` int(11) NOT NULL,
  `id_task` int(11) NOT NULL,
  `nota` text DEFAULT NULL,
  `tipo_nota` varchar(255) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `timesheet`
--

CREATE TABLE `timesheet` (
  `id` int(11) NOT NULL,
  `user_id` varchar(255) NOT NULL,
  `cost` double(10,4) NOT NULL,
  `ore_lav` int(11) NOT NULL,
  `period` varchar(7) NOT NULL,
  `status` varchar(255) NOT NULL,
  `error_message` text DEFAULT NULL,
  `company_id` int(11) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `timesheet_detail`
--

CREATE TABLE `timesheet_detail` (
  `id` int(11) NOT NULL,
  `id_timesheet` int(11) NOT NULL,
  `user_id` varchar(255) NOT NULL,
  `data` date NOT NULL,
  `holiday` int(11) NOT NULL DEFAULT 0,
  `attivita` varchar(255) DEFAULT NULL,
  `dettagli` text DEFAULT NULL,
  `id_project` int(11) DEFAULT NULL,
  `spese` decimal(10,4) DEFAULT NULL,
  `ore` int(11) DEFAULT NULL,
  `prj_avanz_id` int(11) DEFAULT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `timesheet_expenses`
--

CREATE TABLE `timesheet_expenses` (
  `id` int(11) NOT NULL,
  `timesh_detail_id` int(11) NOT NULL,
  `expense_type` varchar(255) NOT NULL,
  `value` decimal(10,4) NOT NULL,
  `note` text DEFAULT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `user`
--

CREATE TABLE `user` (
  `id` int(11) NOT NULL,
  `usr_id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `email` varchar(100) NOT NULL,
  `image_name` longblob DEFAULT NULL,
  `passwd_hash` varchar(255) DEFAULT NULL,
  `failed_attempt` int(11) NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `reset_password` tinyint(1) NOT NULL DEFAULT 0,
  `reset_link_sent` tinyint(1) NOT NULL DEFAULT 0,
  `token_reset` varchar(250) DEFAULT NULL,
  `token_reset_expire` datetime DEFAULT NULL,
  `company_id` int(11) NOT NULL,
  `gruppo` varchar(250) DEFAULT NULL,
  `scheduler` varchar(250) DEFAULT NULL,
  `sede` varchar(250) DEFAULT NULL,
  `lang` varchar(250) DEFAULT NULL,
  `costo` double(10,4) NOT NULL DEFAULT 0.0000,
  `ore_lav` int(11) NOT NULL DEFAULT 8,
  `ferie_annuali` double(10,4) NOT NULL DEFAULT 0.0000,
  `permessi_annuali` double(10,4) NOT NULL DEFAULT 0.0000,
  `site_id` int(11) DEFAULT NULL,
  `notification_mail` tinyint(1) NOT NULL DEFAULT 0,
  `read_notification_time` timestamp NULL DEFAULT NULL,
  `push_notification_time` timestamp NULL DEFAULT NULL,
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `dashboard_default` varchar(250) DEFAULT NULL,
  `welcome_message` tinyint(1) NOT NULL DEFAULT 0,
  `valid` tinyint(1) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `user_session`
--

CREATE TABLE `user_session` (
  `id` int(11) NOT NULL,
  `usr_id` varchar(64) NOT NULL,
  `token` varchar(250) DEFAULT NULL,
  `token_expire` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `user_skill`
--

CREATE TABLE `user_skill` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `nome` varchar(255) NOT NULL,
  `descrizione` text DEFAULT NULL,
  `livello` varchar(255) DEFAULT NULL,
  `data_inizio` date DEFAULT NULL,
  `data_scadenza` date DEFAULT NULL,
  `tipologia` varchar(255) NOT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Struttura della tabella `watcher`
--

CREATE TABLE `watcher` (
  `id` int(11) NOT NULL,
  `codice` varchar(255) NOT NULL,
  `tipo` varchar(255) NOT NULL,
  `company_id` int(11) NOT NULL,
  `username` varchar(255) NOT NULL,
  `editabile` int(1) NOT NULL DEFAULT 1,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  `tms_upd` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `utente_ins` varchar(255) NOT NULL,
  `utente_upd` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

--
-- Indici per le tabelle scaricate
--

--
-- Indici per le tabelle `client`
--
ALTER TABLE `client`
  ADD PRIMARY KEY (`id`);

--
-- Indici per le tabelle `client_note`
--
ALTER TABLE `client_note`
  ADD PRIMARY KEY (`id`),
  ADD KEY `id_client` (`id_client`);

--
-- Indici per le tabelle `client_person`
--
ALTER TABLE `client_person`
  ADD PRIMARY KEY (`id`);

--
-- Indici per le tabelle `company`
--
ALTER TABLE `company`
  ADD PRIMARY KEY (`id`);

--
-- Indici per le tabelle `cron`
--
ALTER TABLE `cron`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `idx_cron_job_key` (`job_key`);

--
-- Indici per le tabelle `employee`
--
ALTER TABLE `employee`
  ADD PRIMARY KEY (`id`);

--
-- Indici per le tabelle `employee_note`
--
ALTER TABLE `employee_note`
  ADD PRIMARY KEY (`id`),
  ADD KEY `id_employee` (`id_employee`);

--
-- Indici per le tabelle `events`
--
ALTER TABLE `events`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_events_users_read` (`users`,`read_date`);

--
-- Indici per le tabelle `files`
--
ALTER TABLE `files`
  ADD PRIMARY KEY (`id`);

--
-- Indici per le tabelle `invoice`
--
ALTER TABLE `invoice`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `numero` (`numero`,`company_id`),
  ADD KEY `cli_intestazione` (`cli_intestazione`),
  ADD KEY `data_emissione` (`data_emissione`),
  ADD KEY `data_scadenza` (`data_scadenza`);

--
-- Indici per le tabelle `invoice_detail`
--
ALTER TABLE `invoice_detail`
  ADD PRIMARY KEY (`id`),
  ADD KEY `invoice_id` (`invoice_id`);

--
-- Indici per le tabelle `issue`
--
ALTER TABLE `issue`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `codice` (`codice`,`company_id`),
  ADD KEY `id_padre` (`id_padre`),
  ADD KEY `stato` (`stato`),
  ADD KEY `assegnatario` (`assegnatario`),
  ADD KEY `data_scadenza` (`data_scadenza`),
  ADD KEY `data_completamento` (`data_completamento`),
  ADD KEY `id_progetto` (`id_progetto`);

--
-- Indici per le tabelle `issue_note`
--
ALTER TABLE `issue_note`
  ADD PRIMARY KEY (`id`),
  ADD KEY `id_issue` (`id_issue`);

--
-- Indici per le tabelle `login_log`
--
ALTER TABLE `login_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_login_log_company_date` (`company_id`,`tms_ins`),
  ADD KEY `idx_login_log_tms` (`tms_ins`);

--
-- Indici per le tabelle `project`
--
ALTER TABLE `project`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `codice_unique` (`codice`,`company_id`),
  ADD KEY `codice` (`codice`),
  ADD KEY `stato` (`stato`);

--
-- Indici per le tabelle `project_avanzamento`
--
ALTER TABLE `project_avanzamento`
  ADD PRIMARY KEY (`id`),
  ADD KEY `tipologia` (`tipologia`),
  ADD KEY `id_progetto` (`id_progetto`),
  ADD KEY `id_invoice` (`id_invoice`);

--
-- Indici per le tabelle `project_note`
--
ALTER TABLE `project_note`
  ADD PRIMARY KEY (`id`),
  ADD KEY `id_project` (`id_project`);

--
-- Indici per le tabelle `quotation`
--
ALTER TABLE `quotation`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `codice` (`codice`,`company_id`);

--
-- Indici per le tabelle `quotation_activity`
--
ALTER TABLE `quotation_activity`
  ADD PRIMARY KEY (`id`),
  ADD KEY `id_quotation` (`id_quotation`);

--
-- Indici per le tabelle `quotation_note`
--
ALTER TABLE `quotation_note`
  ADD PRIMARY KEY (`id`),
  ADD KEY `id_offer` (`id_quotation`);

--
-- Indici per le tabelle `schedule`
--
ALTER TABLE `schedule`
  ADD PRIMARY KEY (`id`);

--
-- Indici per le tabelle `sprint`
--
ALTER TABLE `sprint`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `codice` (`codice`);

--
-- Indici per le tabelle `system_variables`
--
ALTER TABLE `system_variables`
  ADD PRIMARY KEY (`id`);

--
-- Indici per le tabelle `task`
--
ALTER TABLE `task`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `codice` (`codice`,`company_id`),
  ADD KEY `id_padre` (`id_padre`),
  ADD KEY `stato` (`stato`),
  ADD KEY `assegnatario` (`assegnatario`),
  ADD KEY `data_fine` (`data_fine`),
  ADD KEY `data_completamento` (`data_completamento`),
  ADD KEY `id_progetto` (`id_progetto`);

--
-- Indici per le tabelle `task_note`
--
ALTER TABLE `task_note`
  ADD PRIMARY KEY (`id`),
  ADD KEY `id_task` (`id_task`);

--
-- Indici per le tabelle `timesheet`
--
ALTER TABLE `timesheet`
  ADD PRIMARY KEY (`id`),
  ADD KEY `status` (`status`);

--
-- Indici per le tabelle `timesheet_detail`
--
ALTER TABLE `timesheet_detail`
  ADD PRIMARY KEY (`id`),
  ADD KEY `id_project` (`id_project`),
  ADD KEY `user` (`user_id`),
  ADD KEY `id_timesheet` (`id_timesheet`);

--
-- Indici per le tabelle `timesheet_expenses`
--
ALTER TABLE `timesheet_expenses`
  ADD PRIMARY KEY (`id`);

--
-- Indici per le tabelle `user`
--
ALTER TABLE `user`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `usr_id` (`usr_id`),
  ADD UNIQUE KEY `name` (`name`,`company_id`);

--
-- Indici per le tabelle `user_session`
--
ALTER TABLE `user_session`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `token` (`token`),
  ADD KEY `usr_id` (`usr_id`);

--
-- Indici per le tabelle `user_skill`
--
ALTER TABLE `user_skill`
  ADD PRIMARY KEY (`id`);

--
-- Indici per le tabelle `watcher`
--
ALTER TABLE `watcher`
  ADD PRIMARY KEY (`id`),
  ADD KEY `codice` (`codice`),
  ADD KEY `tipo` (`tipo`),
  ADD KEY `username` (`username`);

--
-- AUTO_INCREMENT per le tabelle scaricate
--

--
-- AUTO_INCREMENT per la tabella `client`
--
ALTER TABLE `client`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `client_note`
--
ALTER TABLE `client_note`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `client_person`
--
ALTER TABLE `client_person`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `company`
--
ALTER TABLE `company`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `cron`
--
ALTER TABLE `cron`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `employee`
--
ALTER TABLE `employee`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `employee_note`
--
ALTER TABLE `employee_note`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `events`
--
ALTER TABLE `events`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `files`
--
ALTER TABLE `files`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `invoice`
--
ALTER TABLE `invoice`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `invoice_detail`
--
ALTER TABLE `invoice_detail`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `issue`
--
ALTER TABLE `issue`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `issue_note`
--
ALTER TABLE `issue_note`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `login_log`
--
ALTER TABLE `login_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `project`
--
ALTER TABLE `project`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `project_avanzamento`
--
ALTER TABLE `project_avanzamento`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `project_note`
--
ALTER TABLE `project_note`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `quotation`
--
ALTER TABLE `quotation`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `quotation_activity`
--
ALTER TABLE `quotation_activity`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `quotation_note`
--
ALTER TABLE `quotation_note`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `schedule`
--
ALTER TABLE `schedule`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `sprint`
--
ALTER TABLE `sprint`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `system_variables`
--
ALTER TABLE `system_variables`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `task`
--
ALTER TABLE `task`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `task_note`
--
ALTER TABLE `task_note`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `timesheet`
--
ALTER TABLE `timesheet`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `timesheet_detail`
--
ALTER TABLE `timesheet_detail`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `timesheet_expenses`
--
ALTER TABLE `timesheet_expenses`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `user`
--
ALTER TABLE `user`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `user_session`
--
ALTER TABLE `user_session`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `user_skill`
--
ALTER TABLE `user_skill`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT per la tabella `watcher`
--
ALTER TABLE `watcher`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- Registro dei job cron (vedi CronService::jobRegistry(); bin/cron-master.php
-- li esegue quando l'espressione di `time_esecuzione` combacia col minuto
-- corrente). Orari e abilitazione sono modificabili dal pannello
-- SuperAdmin > Cron. Ogni job_key deve avere una voce in jobRegistry().
--
INSERT INTO `cron` (`job_key`, `descrizione`, `time_esecuzione`, `abilitato`, `stato`, `esecuzione_singola`) VALUES
('cleanup-orphan-files', 'Rimuove dal disco i file allegati di record cancellati e marca come cancellati quelli orfani', '30 2 * * *', 1, 'idle', 0),
('send-pending-mail', 'Riprova l\'invio delle email di primo accesso e reset password rimaste in sospeso', '*/5 * * * *', 1, 'idle', 0),
('send-notifications', 'Invia agli utenti il digest email delle notifiche non ancora spedite', '0 8 * * 1,2,3,4,5', 1, 'idle', 0),
('generate-saas-invoices', 'Genera le fatture di abbonamento SaaS in scadenza per le company', '0 4 * * *', 1, 'idle', 0),
-- Gira ogni giorno: è la funzione stessa (ProjectForecastService::purgeDue())
-- a decidere per quali company è "il giorno giusto", confrontando la data
-- odierna con company.forecast_purge_day (impostabile per company dal tab
-- Fatturazione della company).
('purge-project-forecasts', 'Ripulisce i costi/ricavi previsionali di mesi ormai passati (una company al giorno impostato da ciascuna)', '0 3 * * *', 1, 'idle', 0);

COMMIT;

/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
-- --------------------------------------------------------

--
-- Migrazioni del database (vedi sql/migrations/ e src/Support/Migrator.php).
-- Questo schema è già aggiornato: tutte le migrazioni risultano applicate.
-- Ogni nuova migrazione va aggiunta qui sotto E come file in sql/migrations/.
--

CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `name` varchar(190) NOT NULL,
  `applied_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Stati personalizzabili di task e issue (per company)
CREATE TABLE IF NOT EXISTS `company_status` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `company_id` int(11) NOT NULL,
  `entity` varchar(10) NOT NULL,
  `nome` varchar(60) NOT NULL,
  `posizione` int(11) NOT NULL DEFAULT 0,
  `finale` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_company_status` (`company_id`,`entity`,`nome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sedi della company con festività dedicate
CREATE TABLE IF NOT EXISTS `company_site` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `company_id` int(11) NOT NULL,
  `nome` varchar(100) NOT NULL,
  `paese` char(2) NOT NULL DEFAULT 'IT',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_company_site` (`company_id`,`nome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `company_site_holiday` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `site_id` int(11) NOT NULL,
  `data` date NOT NULL,
  `descrizione` varchar(150) NOT NULL DEFAULT '',
  `ricorrente` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_site_holiday_site` (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


INSERT IGNORE INTO `schema_migrations` (`name`) VALUES
('0001_project_avanzamento_id_invoice'),
('0002_company_bic_banca'),
('0003_backfill_avanzamento_id_invoice'),
('0004_invoice_tipo_doc_codes'),
('0005_company_status'),
('0006_company_sites');

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
