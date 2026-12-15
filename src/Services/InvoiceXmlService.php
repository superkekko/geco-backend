<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;
use FatturaPA;

require_once __DIR__ . '/../../vendor-extra/fatturapa/fatturapa.php';

/**
 * Genera l'XML FatturaPA per una fattura, usando la libreria s2software/fatturapa
 * (vendorizzata in vendor-extra/fatturapa — non installata via Composer per scelta).
 */
class InvoiceXmlService
{
    public function __construct(
        private readonly MeekroDB $db,
    ) {}

    public function generate(int $invoiceId, int $companyId): ?string
    {
        $invoice = $this->db->queryFirstRow(
            'SELECT * FROM invoice WHERE id = %i AND company_id = %i', $invoiceId, $companyId
        );
        if (!$invoice) {
            return null;
        }

        $rows = $this->db->query('SELECT * FROM invoice_detail WHERE invoice_id = %i', $invoiceId);
        $company = $this->db->queryFirstRow('SELECT * FROM company WHERE id = %i', $companyId);

        $mittenteAddr = $this->parseAddress($invoice['for_sede']);
        $destAddr     = $this->parseAddress($invoice['cli_sede']);

        $fattura = new FatturaPA('FPR12');

        $fattura->set_mittente([
            'ragsoc'     => $invoice['for_intestazione'],
            'indirizzo'  => $mittenteAddr['via'],
            'cap'        => $mittenteAddr['cap'],
            'comune'     => $mittenteAddr['comune'],
            'prov'       => $mittenteAddr['prov'],
            'paese'      => $mittenteAddr['paese'],
            'piva'       => $this->stripCountryPrefix($invoice['for_piva']),
            'regimefisc' => $company['regime_fiscale'] ?? 'RF01',
        ]);

        $fattura->set_destinatario([
            'ragsoc'   => $invoice['cli_intestazione'],
            'indirizzo'=> $destAddr['via'],
            'cap'      => $destAddr['cap'],
            'comune'   => $destAddr['comune'],
            'prov'     => $destAddr['prov'],
            'paese'    => $destAddr['paese'],
            'piva'     => $this->stripCountryPrefix($invoice['cli_piva']),
            'sdi_pec'  => $invoice['cli_pec'] ?: null,
        ]);

        $fattura->set_intestazione([
            'tipodoc' => $this->mapTipoDoc($invoice['tipo_doc']),
            'valuta'  => $invoice['valuta'] ?? $company['valuta'] ?? 'EUR',
            'data'    => $invoice['data_emissione'],
            'numero'  => $invoice['numero'],
        ]);

        $num = 1;
        foreach ($rows as $row) {
            $riga = [
                'num'         => $num,
                'descrizione' => trim(($row['codice'] ?? '') . ' ' . $row['descrizione']),
                'prezzo'      => FatturaPA::dec($row['importo_unitario'] ?: $row['imponibile']),
                'qta'         => FatturaPA::dec($row['quantita'] ?: 1),
                'importo'     => FatturaPA::dec($row['imponibile'] - $row['sconto']),
                'perciva'     => FatturaPA::dec($row['aliquota_iva']),
            ];
            if (!empty($row['sconto']) && (float) $row['sconto'] > 0 && !empty($row['quantita'])) {
                $riga['sconto'] = ['Tipo' => 'SC', 'Importo' => FatturaPA::dec($row['sconto'] / $row['quantita'])];
            }
            $fattura->add_riga($riga);
            $num++;
        }

        $imponibile = array_sum(array_column($rows, 'imponibile'));
        $sconto     = array_sum(array_column($rows, 'sconto'));

        if (!empty($invoice['for_cassaprevidenziale'])) {
            $imponibileCassa = ($imponibile - $sconto) * ((float) $invoice['for_aliquotacassa'] / 100);

            $fattura->add_node('FatturaElettronicaBody/DatiGenerali/DatiGeneraliDocumento/DatiCassaPrevidenziale', [
                'TipoCassa'              => $invoice['for_cassaprevidenziale'],
                'AlCassa'                => FatturaPA::dec($invoice['for_aliquotacassa']),
                'ImportoContributoCassa' => FatturaPA::dec($imponibileCassa),
                'ImponibileCassa'        => FatturaPA::dec($imponibile),
                'AliquotaIVA'            => FatturaPA::dec($invoice['for_ivacassa']),
            ]);

            $fattura->add_totali([
                'importo' => FatturaPA::dec($imponibile - $sconto + $imponibileCassa),
                'perciva' => FatturaPA::dec($invoice['for_ivacassa']),
                'iva'     => FatturaPA::dec($imponibileCassa * (float) $invoice['for_ivacassa'] / 100),
            ]);
        } else {
            $grouped = [];
            foreach ($rows as $row) {
                $aliquota = $row['aliquota_iva'];
                $grouped[$aliquota]['imponibile'] = ($grouped[$aliquota]['imponibile'] ?? 0) + $row['imponibile'];
                $grouped[$aliquota]['sconto']     = ($grouped[$aliquota]['sconto']     ?? 0) + $row['sconto'];
                $grouped[$aliquota]['imposta']    = ($grouped[$aliquota]['imposta']    ?? 0) + $row['imposta'];
            }
            foreach ($grouped as $aliquota => $tot) {
                $fattura->add_totali([
                    'importo' => FatturaPA::dec($tot['imponibile'] - $tot['sconto']),
                    'perciva' => FatturaPA::dec($aliquota),
                    'iva'     => FatturaPA::dec($tot['imposta']),
                ]);
            }
        }

        if (!empty($company['iban'])) {
            $totale = $imponibile - $sconto + array_sum(array_column($rows, 'imposta'));
            $fattura->add_pagamento(['condizioni' => 'TP02'], [
                'modalita' => $company['tipo_pagamento'] ?? 'MP05',
                'totale'   => FatturaPA::dec($totale),
                'scadenza' => $invoice['data_scadenza'],
                'istituto' => $company['banca'] ?? null,
                'iban'     => $company['iban'],
            ]);
        }

        return $fattura->get_xml();
    }

    public function filename(int $invoiceId, int $companyId): string
    {
        $invoice = $this->db->queryFirstRow('SELECT for_piva, id FROM invoice WHERE id = %i AND company_id = %i', $invoiceId, $companyId);
        $piva = $this->stripCountryPrefix($invoice['for_piva'] ?? '00000000000');
        return $piva . '_' . str_pad((string) $invoiceId, 5, '0', STR_PAD_LEFT) . '.xml';
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------

    /**
     * L'indirizzo è salvato come stringa unica "via, cap, città, provincia, nazione"
     * (stessa convenzione usata nei form Cliente/Company del frontend).
     */
    private function parseAddress(?string $address): array
    {
        $parts = array_map('trim', explode(',', (string) $address));
        return [
            'via'    => $parts[0] ?? '',
            'cap'    => $parts[1] ?? '',
            'comune' => $parts[2] ?? '',
            'prov'   => $parts[3] ?? '',
            'paese'  => !empty($parts[4]) ? $parts[4] : 'IT',
        ];
    }

    private function stripCountryPrefix(?string $piva): string
    {
        $piva = trim((string) $piva);
        if (preg_match('/^[A-Z]{2}/', $piva)) {
            return substr($piva, 2);
        }
        return $piva;
    }

    /** tipo_doc in geco è testo libero in italiano (Fattura/Nota di credito/...); l'XML SDI vuole i codici TDxx. */
    /** La fattura elettronica SDI esiste solo per le fatture emesse in lingua italiana (profilo it). */
    public function isAvailable(int $invoiceId, int $companyId): bool
    {
        $lang = $this->db->queryFirstField(
            'SELECT COALESCE(i.lingua, c.lingua, %s) FROM invoice i LEFT JOIN company c ON c.id = i.company_id WHERE i.id = %i AND i.company_id = %i',
            'it', $invoiceId, $companyId
        );
        return ($lang ?: 'it') === 'it';
    }

    private function mapTipoDoc(string $tipoDoc): string
    {
        return match ($tipoDoc) {
            'Nota di credito' => 'TD04',
            'Nota debito'     => 'TD05',
            'Parcella'        => 'TD06',
            default           => 'TD01', // Fattura
        };
    }
}
