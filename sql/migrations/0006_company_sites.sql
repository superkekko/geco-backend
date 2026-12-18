-- Sedi della company con festività dedicate; collegamento utente -> sede.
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

ALTER TABLE `user` ADD COLUMN IF NOT EXISTS `site_id` int(11) DEFAULT NULL;
