-- Stati personalizzabili per company di task e issue.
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

-- Stati di default per ogni company esistente
INSERT IGNORE INTO `company_status` (`company_id`,`entity`,`nome`,`posizione`,`finale`)
SELECT c.`id`, d.`entity`, d.`nome`, d.`posizione`, d.`finale`
FROM `company` c
JOIN (
  SELECT 'task' AS `entity`, 'Da fare' AS `nome`, 1 AS `posizione`, 0 AS `finale`
  UNION ALL SELECT 'task', 'In corso', 2, 0
  UNION ALL SELECT 'task', 'Completato', 3, 1
  UNION ALL SELECT 'issue', 'Aperta', 1, 0
  UNION ALL SELECT 'issue', 'In corso', 2, 0
  UNION ALL SELECT 'issue', 'Chiusa', 3, 1
) d;

-- Stati già in uso su task/issue ma non previsti dai default (es. 'In verifica'): restano validi
INSERT IGNORE INTO `company_status` (`company_id`,`entity`,`nome`,`posizione`,`finale`)
SELECT DISTINCT t.`company_id`, 'task', t.`stato`, 50, 0 FROM `task` t
WHERE t.`stato` IS NOT NULL AND t.`stato` <> '' AND t.`company_id` IN (SELECT `id` FROM `company`);
INSERT IGNORE INTO `company_status` (`company_id`,`entity`,`nome`,`posizione`,`finale`)
SELECT DISTINCT i.`company_id`, 'issue', i.`stato`, 50, 0 FROM `issue` i
WHERE i.`stato` IS NOT NULL AND i.`stato` <> '' AND i.`company_id` IN (SELECT `id` FROM `company`);
