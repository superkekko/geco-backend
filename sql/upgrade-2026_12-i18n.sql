-- Aggiornamento dicembre 2026 (internazionalizzazione): lingua/profilo della company.
-- it = fatturazione elettronica SDI (XML + PDF); en = solo PDF in inglese.
-- Rieseguibile senza danni. Le company esistenti restano in italiano.

ALTER TABLE `company`
  ADD COLUMN IF NOT EXISTS `lingua` varchar(5) NOT NULL DEFAULT 'it'
  COMMENT 'Lingua/profilo della company: it = fatturazione elettronica SDI (XML + PDF), en = solo PDF in inglese'
  AFTER `regime_fiscale`;

-- Lingua e valuta di emissione sulla fattura: restano quelle con cui è stata emessa anche se
-- la company cambia profilo. Le fatture esistenti prendono il profilo attuale della company
-- (la UPDATE tocca solo le righe ancora senza valore: rieseguirla non sovrascrive nulla).
ALTER TABLE `invoice`
  ADD COLUMN IF NOT EXISTS `lingua` varchar(5) DEFAULT NULL COMMENT 'Lingua di emissione (it|en), fissata alla creazione' AFTER `cond_pagamento`,
  ADD COLUMN IF NOT EXISTS `valuta` varchar(3) DEFAULT NULL COMMENT 'Valuta di emissione (EUR|USD), fissata alla creazione' AFTER `lingua`;

UPDATE `invoice` i LEFT JOIN `company` c ON c.id = i.company_id
   SET i.lingua = COALESCE(c.lingua, 'it'), i.valuta = COALESCE(c.valuta, 'EUR')
 WHERE i.lingua IS NULL;
