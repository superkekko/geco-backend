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

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    public function filename(int $invoiceId, int $companyId): string
    {
        $numero = $this->db->queryFirstField('SELECT numero FROM invoice WHERE id = %i AND company_id = %i', $invoiceId, $companyId);
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $numero) ?: (string) $invoiceId;
        return "fattura_{$safe}.pdf";
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------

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
            $invoice['for_piva'] ? 'P.IVA ' . $this->esc($invoice['for_piva']) : null,
            $invoice['for_cf'] ? 'CF ' . $this->esc($invoice['for_cf']) : null,
            $invoice['for_mail'] ?: null,
        ]));

        $destinatario = implode('<br>', array_filter([
            "<strong>{$this->esc($invoice['cli_intestazione'])}</strong>",
            $this->esc($invoice['cli_sede']),
            $invoice['cli_piva'] ? 'P.IVA ' . $this->esc($invoice['cli_piva']) : null,
            $invoice['cli_pec'] ?: null,
        ]));

        $html = "<!doctype html><html><head><style>{$style}</style></head><body>";
        $html .= "<table id='company'><tr><td>{$destinatario}</td><td class='right'>{$mittente}</td></tr></table>";
        $html .= "<div id='bigi'>{$this->esc($invoice['tipo_doc'])} — {$this->esc($invoice['numero'])}</div>";

        $html .= "<table id='billship'><tr>";
        $html .= "<td>Data emissione: " . $this->formatDate($invoice['data_emissione']) . "<br>";
        $html .= "Data scadenza: " . $this->formatDate($invoice['data_scadenza']) . "</td>";
        $html .= "<td class='right'>Condizioni: " . $this->esc($invoice['cond_pagamento']) . "</td>";
        $html .= "</tr></table>";

        $hasSconto = array_sum(array_column($rows, 'sconto')) > 0;

        $html .= "<table id='items'><tr><th>Codice</th><th>Descrizione</th><th class='right'>Aliquota</th>"
            . "<th class='right'>Imponibile</th>" . ($hasSconto ? "<th class='right'>Sconto</th>" : '')
            . "<th class='right'>Imposta</th></tr>";

        foreach ($rows as $row) {
            $html .= "<tr><td>{$this->esc($row['codice'] ?? '')}</td><td>{$this->esc($row['descrizione'])}</td>"
                . "<td class='right'>{$this->esc($row['aliquota_iva'])}%</td>"
                . "<td class='right'>" . $this->money($row['imponibile']) . "</td>"
                . ($hasSconto ? "<td class='right'>" . $this->money($row['sconto']) . "</td>" : '')
                . "<td class='right'>" . $this->money($row['imposta']) . "</td></tr>";
        }

        $colspan = $hasSconto ? 5 : 4;
        $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>Imponibile</td><td class='right'>" . $this->money($totals['imponibile']) . "</td></tr>";
        if ($totals['sconto'] > 0) {
            $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>Sconto</td><td class='right'>-" . $this->money($totals['sconto']) . "</td></tr>";
        }
        if ($totals['imponibile_cassa'] > 0) {
            $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>Cassa previdenziale</td><td class='right'>" . $this->money($totals['imponibile_cassa']) . "</td></tr>";
        }
        $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>Imposta</td><td class='right'>" . $this->money($totals['imposta']) . "</td></tr>";
        $html .= "<tr class='ttl'><td colspan='{$colspan}' class='right'>Totale</td><td class='right'>" . $this->money($totals['totale']) . "</td></tr>";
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

    private function money(mixed $v): string
    {
        return number_format((float) $v, 2, ',', '.') . ' €';
    }

    private function formatDate(?string $date): string
    {
        if (empty($date)) return '—';
        $ts = strtotime($date);
        return $ts ? date('d/m/Y', $ts) : $date;
    }
}
