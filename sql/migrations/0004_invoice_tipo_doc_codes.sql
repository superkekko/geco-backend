-- tipo_doc delle fatture: da nome italiano al codice SDI (come salva il frontend).
UPDATE `invoice` SET `tipo_doc` = 'TD01' WHERE `tipo_doc` = 'Fattura';
UPDATE `invoice` SET `tipo_doc` = 'TD04' WHERE `tipo_doc` = 'Nota di credito';
UPDATE `invoice` SET `tipo_doc` = 'TD05' WHERE `tipo_doc` = 'Nota debito';
UPDATE `invoice` SET `tipo_doc` = 'TD06' WHERE `tipo_doc` = 'Parcella';
