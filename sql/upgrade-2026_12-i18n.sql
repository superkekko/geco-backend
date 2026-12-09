-- Aggiornamento dicembre 2026 (internazionalizzazione): lingua/profilo della company.
-- it = fatturazione elettronica SDI (XML + PDF); en = solo PDF in inglese.
-- Rieseguibile senza danni. Le company esistenti restano in italiano.

ALTER TABLE `company`
  ADD COLUMN IF NOT EXISTS `lingua` varchar(5) NOT NULL DEFAULT 'it'
  COMMENT 'Lingua/profilo della company: it = fatturazione elettronica SDI (XML + PDF), en = solo PDF in inglese'
  AFTER `regime_fiscale`;
