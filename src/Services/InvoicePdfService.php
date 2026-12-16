<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;
use Dompdf\Dompdf;
use Dompdf\Options;

require_once __DIR__ . '/../../vendor-extra/dompdf/autoload.inc.php';

/**
 * Genera il PDF di una fattura con dompdf (vendorizzato in vendor-extra/dompdf,
 * non installato via Composer per scelta).
 *
 * Il PDF non include il logo aziendale e usa una formattazione numerica fissa
 * all'italiana (non configurabile per company).
 */
class InvoicePdfService
{
    /** Testi del PDF per lingua della company (it = default). */
    private const TEXTS = [
        'it' => [
            'vat' => 'P.IVA', 'tax_code' => 'CF', 'issue_date' => 'Data emissione', 'due_date' => 'Data scadenza',
            'terms' => 'Condizioni', 'iban' => 'IBAN', 'bic' => 'BIC/SWIFT', 'bank' => 'Banca', 'code' => 'Codice', 'description' => 'Descrizione', 'rate' => 'Aliquota',
            'net' => 'Imponibile', 'discount' => 'Sconto', 'pension_fund' => 'Cassa previdenziale', 'tax' => 'Imposta',
            'total' => 'Totale', 'file_prefix' => 'fattura_',
        ],
        'en' => [
            'vat' => 'VAT no.', 'tax_code' => 'Tax code', 'issue_date' => 'Issue date', 'due_date' => 'Due date',
            'terms' => 'Payment terms', 'iban' => 'IBAN / Account no.', 'bic' => 'BIC/SWIFT', 'bank' => 'Bank', 'code' => 'Code', 'description' => 'Description', 'rate' => 'Rate',
            'net' => 'Net amount', 'discount' => 'Discount', 'pension_fund' => 'Pension fund contribution', 'tax' => 'Tax',
            'total' => 'Total', 'file_prefix' => 'invoice_',
        ],
    ];

    /** tipo_doc è salvato in italiano: nome del documento nelle altre lingue. */
    private const DOC_TYPES_EN = [
        'Fattura' => 'Invoice', 'Nota di credito' => 'Credit note', 'Nota debito' => 'Debit note', 'Parcella' => 'Fee note',
    ];

    /** Modalità di pagamento (codici SDI usati come condizione di pagamento). */
    private const PAYMENT_TERMS_EN = [
        'MP05' => 'Bank transfer', 'MP08' => 'Payment card', 'MP12' => 'Direct debit (RIBA)',
    ];

    private const CURRENCY_SYMBOLS = ['EUR' => '€', 'USD' => '$'];

    // Profilo della company emittente per il documento in corso (impostato da generate()).
    private string $lang = 'it';
    private string $currency = 'EUR';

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

        $rows = $this->db->query(
            'SELECT * FROM invoice_detail WHERE invoice_id = %i ORDER BY id', $invoiceId
        );

        $this->loadProfile($invoiceId, $companyId);

        $imponibile = array_sum(array_column($rows, 'imponibile'));
        $sconto     = array_sum(array_column($rows, 'sconto'));
        $imposta    = array_sum(array_column($rows, 'imposta'));

        $imponibileCassa = 0.0;
        $impostaCassa    = 0.0;
        if (!empty($invoice['for_cassaprevidenziale'])) {
            $imponibileCassa = ($imponibile - $sconto) * ((float) $invoice['for_aliquotacassa'] / 100);
            $impostaCassa    = $imponibileCassa * ((float) $invoice['for_ivacassa'] / 100);
        }

        $totale = $imponibile - $sconto + $imponibileCassa + $imposta + $impostaCassa;

        $html = $this->buildHtml($invoice, $rows, [
            'imponibile'       => $imponibile,
            'sconto'           => $sconto,
            'imponibile_cassa' => $imponibileCassa,
            'imposta'          => $imposta + $impostaCassa,
            'totale'           => $totale,
        ]);

        $options = new Options();
        $options->setDpi(150);
        $options->setIsHtml5ParserEnabled(true);
        $options->setIsRemoteEnabled(false);
        $options->setChroot(sys_get_temp_dir());

        // dompdf 1.x emette avvisi E_DEPRECATED su PHP 8.2+: con display_errors attivo (sviluppo)
        // finirebbero dentro il PDF corrompendolo. Li sopprimiamo solo durante il rendering.
        $previous = error_reporting(error_reporting() & ~E_DEPRECATED);
        try {
            $dompdf = new Dompdf($options);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            return $dompdf->output();
        } finally {
            error_reporting($previous);
        }
    }

    public function filename(int $invoiceId, int $companyId): string
    {
        $numero = $this->db->queryFirstField('SELECT numero FROM invoice WHERE id = %i AND company_id = %i', $invoiceId, $companyId);
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $numero) ?: (string) $invoiceId;
        $this->loadProfile($invoiceId, $companyId);
        return $this->tx('file_prefix') . "{$safe}.pdf";
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------

    /** Lingua e valuta sono quelle registrate sulla fattura all'emissione; solo se mancano si usa il profilo attuale della company. */
    private function loadProfile(int $invoiceId, int $companyId): void
    {
        $p = $this->db->queryFirstRow(
            'SELECT i.lingua, i.valuta, c.lingua AS c_lingua, c.valuta AS c_valuta
               FROM invoice i LEFT JOIN company c ON c.id = i.company_id
              WHERE i.id = %i AND i.company_id = %i', $invoiceId, $companyId
        ) ?: [];
        $lang = $p['lingua'] ?? $p['c_lingua'] ?? 'it';
        $this->lang     = isset(self::TEXTS[$lang]) ? $lang : 'it';
        $this->currency = $p['valuta'] ?? $p['c_valuta'] ?? 'EUR';
    }

    private function tx(string $key): string
    {
        return self::TEXTS[$this->lang][$key];
    }

    private function buildHtml(array $invoice, array $rows, array $totals): string
    {
        $style = "html,body{font-family:Calibri;font-size:20px;color:#1B2430}"
            . "#bigi{margin-bottom:20px;font-size:22px;font-weight:bold;color:#2B5D6B}"
            . "#company,#billship{width:100%;margin-bottom:24px}"
            . "#billship,#items{width:100%;border-collapse:collapse}"
            . "#billship td{width:50%;vertical-align:top}"
            . "#items td,#items th{padding:8px}"
            . "#items th{text-align:left;border-top:2px solid #1B2430;border-bottom:2px solid #1B2430;font-size:18px;text-transform:uppercase}"
            . "#items td{border-bottom:1px solid #E2E6EA;font-size:18px}"
            . ".right{text-align:right}"
            . ".ttl{background:#F6F7F9;font-weight:700}"
            . "#notes{background:#F6F7F9;padding:12px;margin-top:24px;font-size:20px}";

        $mittente = implode('<br>', array_filter([
            "<strong>{$this->esc($invoice['for_intestazione'])}</strong>",
            $this->esc($invoice['for_sede']),
            $invoice['for_piva'] ? $this->tx('vat') . ' ' . $this->esc($invoice['for_piva']) : null,
            $invoice['for_cf'] ? $this->tx('tax_code') . ' ' . $this->esc($invoice['for_cf']) : null,
            $invoice['for_mail'] ?: null,
        ]));

        $destinatario = implode('<br>', array_filter([
            "<strong>{$this->esc($invoice['cli_intestazione'])}</strong>",
            $this->esc($invoice['cli_sede']),
            $invoice['cli_piva'] ? $this->tx('vat') . ' ' . $this->esc($invoice['cli_piva']) : null,
            $invoice['cli_pec'] ?: null,
        ]));

        $html = "<!doctype html><html><head><style>{$style}</style></head><body>";
        $html .= "<table id='company'><tr><td>{$destinatario}</td><td class='right'>{$mittente}</td></tr></table>";
        $html .= "<div id='bigi'>{$this->esc($this->docType($invoice['tipo_doc']))} — {$this->esc($invoice['numero'])}</div>";

        $html .= "<table id='billship'><tr>";
        $html .= "<td>" . $this->tx('issue_date') . ": " . $this->formatDate($invoice['data_emissione']) . "<br>";
        $html .= $this->tx('due_date') . ": " . $this->formatDate($invoice['data_scadenza']) . "</td>";
        $html .= "<td class='right'>" . $this->tx('terms') . ": " . $this->esc($this->paymentTerms($invoice['cond_pagamento']))
            . $this->bankDetailsHtml($invoice) . "</td>";
        $html .= "</tr></table>";

        $hasSconto = array_sum(array_column($rows, 'sconto')) > 0;

        $html .= "<table id='items'><tr><th>" . $this->tx('code') . "</th><th>" . $this->tx('description') . "</th><th class='right'>" . $this->tx('rate') . "</th>"
            . "<th class='right'>" . $this->tx('net') . "</th>" . ($hasSconto ? "<th class='right'>" . $this->tx('discount') . "</th>" : '')
            . "<th class='right'>" . $this->tx('tax') . "</th></tr>";

        foreach ($rows as $row) {
            $html .= "<tr><td>{$this->esc($row['codice'] ?? '')}</td><td>{$this->esc($row['descrizione'])}</td>"
                . "<td class='right'>{$this->esc($row['aliquota_iva'])}%</td>"
                . "<td class='right'>" . $this->money($row['imponibile']) . "</td>"
                . ($hasSconto ? "<td class='right'>" . $this->money($row['sconto']) . "</td>" : '')
                . "<td class='right'>" . $this->money($row['imposta']) . "</td></tr>";
        }

        $colspan = $hasSconto ? 5 : 4;
        $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>" . $this->tx('net') . "</td><td class='right'>" . $this->money($totals['imponibile']) . "</td></tr>";
        if ($totals['sconto'] > 0) {
            $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>" . $this->tx('discount') . "</td><td class='right'>-" . $this->money($totals['sconto']) . "</td></tr>";
        }
        if ($totals['imponibile_cassa'] > 0) {
            $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>" . $this->tx('pension_fund') . "</td><td class='right'>" . $this->money($totals['imponibile_cassa']) . "</td></tr>";
        }
        $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>" . $this->tx('tax') . "</td><td class='right'>" . $this->money($totals['imposta']) . "</td></tr>";
        $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>" . $this->tx('total') . "</td><td class='right'>" . $this->money($totals['totale']) . "</td></tr>";
        $html .= "</table>";

        if (!empty($invoice['note'])) {
            $html .= "<div id='notes'>{$this->esc($invoice['note'])}</div>";
        }

        $html .= "</body></html>";
        return $html;
    }

    private function esc(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    private function docType(string $tipoDoc): string
    {
        return $this->lang === 'en' ? (self::DOC_TYPES_EN[$tipoDoc] ?? $tipoDoc) : $tipoDoc;
    }

    /**
     * Con metodo di pagamento MP05 (bonifico) sotto le condizioni vengono riportati
     * i dati bancari configurati nella company (IBAN, BIC/SWIFT, banca), se presenti.
     */
    private function bankDetailsHtml(array $invoice): string
    {
        if (($invoice['cond_pagamento'] ?? '') !== 'MP05') {
            return '';
        }
        $bank = $this->db->queryFirstRow('SELECT iban, bic, banca FROM company WHERE id = %i', $invoice['company_id']);
        if (!$bank || empty($bank['iban'])) {
            return '';
        }
        $lines = ["<strong>" . $this->tx('iban') . ":</strong> " . $this->esc($bank['iban'])];
        if (!empty($bank['bic'])) {
            $lines[] = $this->tx('bic') . ": " . $this->esc($bank['bic']);
        }
        if (!empty($bank['banca'])) {
            $lines[] = $this->tx('bank') . ": " . $this->esc($bank['banca']);
        }
        return '<br>' . implode('<br>', $lines);
    }

    private function paymentTerms(string $cond): string
    {
        return $this->lang === 'en' ? (self::PAYMENT_TERMS_EN[$cond] ?? $cond) : $cond;
    }

    private function money(mixed $v): string
    {
        $symbol = self::CURRENCY_SYMBOLS[$this->currency] ?? $this->currency;
        // it: 1.234,56 €   en: $1,234.56 / €1,234.56
        return $this->lang === 'en'
            ? $symbol . number_format((float) $v, 2, '.', ',')
            : number_format((float) $v, 2, ',', '.') . ' ' . $symbol;
    }

    private function formatDate(?string $date): string
    {
        if (empty($date)) return '—';
        $ts = strtotime($date);
        // en: 09 Dec 2026 (non ambiguo tra formato europeo e americano)
        return $ts ? date($this->lang === 'en' ? 'd M Y' : 'd/m/Y', $ts) : $date;
    }
}
