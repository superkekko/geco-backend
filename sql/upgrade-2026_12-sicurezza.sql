-- Upgrade di sicurezza (dicembre 2026) per installazioni esistenti.
-- Eseguire UNA volta:  mysql -u geco -p geco < sql/upgrade-2026_12-sicurezza.sql
--
-- 1) Blocco account a tempo: nuova colonna user.locked_until
--    (prima 5 tentativi falliti disattivavano l'account in modo permanente).
-- 2) Rate limit per IP su login e recupero password: tabella login_attempt.
-- 3) I refresh token ora sono salvati come hash: le sessioni aperte vengono chiuse
--    (gli utenti dovranno rifare il login).

ALTER TABLE `user`
  ADD COLUMN IF NOT EXISTS `locked_until` datetime DEFAULT NULL AFTER `failed_attempt`;

CREATE TABLE IF NOT EXISTS `login_attempt` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` varchar(16) NOT NULL,
  `ip` varchar(45) NOT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `tms_ins` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_login_attempt_ip` (`kind`,`ip`,`tms_ins`),
  KEY `idx_login_attempt_subject` (`kind`,`subject`,`tms_ins`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

CREATE TABLE IF NOT EXISTS `audit_log` (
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

UPDATE `user_session` SET `token_expire` = NOW() WHERE `token_expire` > NOW();
