-- Collega le righe di ricavo di project_avanzamento alla fattura che le ha generate,
-- così all'annullo della fattura vengono rimosse.
ALTER TABLE `project_avanzamento`
  ADD COLUMN IF NOT EXISTS `id_invoice` int(11) DEFAULT NULL COMMENT 'fattura che ha generato la riga (tipologia fatture)' AFTER `rapportino`;
ALTER TABLE `project_avanzamento`
  ADD KEY IF NOT EXISTS `id_invoice` (`id_invoice`);
