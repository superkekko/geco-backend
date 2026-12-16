-- Riallinea le righe di ricavo create prima della 0001 (id_invoice vuoto): si
-- collegano alla fattura solo se la corrispondenza (progetto + codice + descrizione
-- della riga) è univoca, per non attribuire righe alla fattura sbagliata.
UPDATE `project_avanzamento` pa
  JOIN `invoice_detail` d ON d.id_progetto = pa.id_progetto AND d.codice = pa.codice AND d.descrizione = pa.voce
  SET pa.id_invoice = d.invoice_id
  WHERE pa.tipologia = 'fatture'
    AND pa.id_invoice IS NULL
    AND (SELECT COUNT(*) FROM `invoice_detail` d2
          WHERE d2.id_progetto = pa.id_progetto AND d2.codice = pa.codice AND d2.descrizione = pa.voce) = 1;
