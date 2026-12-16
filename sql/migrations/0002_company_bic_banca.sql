-- Dati bancari della company: BIC/SWIFT e nome della banca (accanto a iban).
ALTER TABLE `company`
  ADD COLUMN IF NOT EXISTS `bic` varchar(11) DEFAULT NULL COMMENT 'BIC/SWIFT della banca (facoltativo)' AFTER `iban`;
ALTER TABLE `company`
  ADD COLUMN IF NOT EXISTS `banca` varchar(100) DEFAULT NULL COMMENT 'Nome della banca (facoltativo)' AFTER `bic`;
