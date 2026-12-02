<?php

require_once 'autoload.inc.php';

function invoicePdf($company, $invoice_type, $head, $billto, $shipto, $items, $notes, $totals, $cassaprevidenziale, $lang, $company_param, $log) {

	// instantiate and use the dompdf class
	$dompdf = new Dompdf\Dompdf();
	$options = $dompdf->getOptions();
	$options->setDpi(150);
	$options->setIsHtml5ParserEnabled(true);
	$options->setIsRemoteEnabled(true);
	$options->setTempDir('../data/tmp');
	if ($log) {
		$options->setLogOutputFile('../data/log/log.htm');
	}
	$dompdf->setOptions($options);
	
	$img = $company[0];
	if (!empty($img)) {
		$imgData = base64_encode(file_get_contents($img));
		$extension = pathinfo(parse_url($img)['path'], PATHINFO_EXTENSION);
		$imgSrc = 'data:image/'.$extension.';base64,' . $imgData;
	}

	// (A) HTML HEADER & STYLES
	$data = "<!DOCTYPE html><html><head><style>".
	"html,body{font-family:DejaVu Sans;font-size:15px}#bigi{margin-bottom:20px;font-size:28px;font-weight:bold;color:#ad132f;padding:10px}#company,#billship{margin-bottom:30px}#company img{max-width:180px;max-height:80px}#billship,#company,#items{width:100%;border-collapse:collapse}#billship td{width:33%}#billship td,#items td,#items th{padding:10px}#items th{text-align:left;border-top:2px solid #000;border-bottom:2px solid #000}#items td{border-bottom:1px solid #ccc}.idesc{color:#999}.ttl{background:#fafafa;font-weight:700}.right{text-align:right}.center{text-align:center}#notes{background:#efefef;padding:10px;margin-top:30px}".
	"</style></head><body><div id='invoice'>";

	// (B) COMPANY
	if (!empty($img)) {
		$data .= "<table id='company'><tr><td><img src='".$imgSrc."'/></td><td class='right'>";
	}else{
		$data .= "<table id='company'><tr><td></td><td class='right'>";
	}
	for ($i = 1; $i < count($company); $i++) {
		$data .= "<div>".$company[$i]."</div>";
	}
	$data .= "</td></tr></table>";
	$data .= "<div id='bigi'>".$invoice_type."</div>";

	// (C) BILL TO
	$data .= "<table id='billship'><tr><td><strong>".$lang['destinatario']."</strong><br>";
	foreach ($billto as $b) {
		if (!empty($b)) {
			$data .= $b."<br>";
		}}

	// (D) SHIP TO
	if (!empty($shipto)) {
		$data .= "</td><td><strong>".$lang['consegna']."</strong><br>";
		foreach ($shipto as $s) {
			$data .= $s."<br>";
		}
	}

	// (E) INVOICE INFO
	$data .= "</td><td>";
	foreach ($head as $key => $value) {
		$data .= "<strong>$key:</strong> $value<br>";
	}
	$data .= "</td></tr></table>";

	// (F) ITEM
	$key = array_keys($totals);
	
	if ($totals[$key[1]] == 0) {
		$data .= "<table id='items'><tr><th>".$lang['codice']."</th><th>".$lang['descrizione']."</th><th>".$lang['aliquota']."</th><th style='width: 120px'>".$lang['imponibile']."</th><th style='width: 120px'>".$lang['imposta']."</th></tr>";
		foreach ($items as $i) {
			$data .= "<tr><td>".$i['codice']."</td><td>".$i['descrizione']."</td><td>".$i['aliquota_iva']."%</td><td class='right'>".formatNumber($company_param, $i['imponibile'], '', true, true)."</td><td class='right'>".formatNumber($company_param, $i['imposta'], '', true, true)."</td></tr>";
		}
	} else {
		$data .= "<table id='items'><tr><th>".$lang['codice']."</th><th>".$lang['descrizione']."</th><th>".$lang['aliquota']."</th><th style='width: 120px'>".$lang['imponibile']."</th><th style='width: 120px'>".$lang['sconto']."</th><th style='width: 120px'>".$lang['imposta']."</th></tr>";
		foreach ($items as $i) {
			$data .= "<tr><td>".$i['codice']."</td><td>".$i['descrizione']."</td><td>".$i['aliquota_iva']."%</td><td class='right'>".formatNumber($company_param, $i['imponibile'], '', true, true)."</td><td class='right'>".formatNumber($company_param, $i['sconto'], '', true, true)."</td><td class='right'>".formatNumber($company_param, $i['imposta'], '', true, true)."</td></tr>";
		}
	}

	// (G) TOTALS
	if ($totals[$key[1]] == 0) {
		$data .= "<tr class='ttl'><td class='right' colspan='4'>".$key[0]."</td><td class='right'>".formatNumber($company_param, $totals[$key[0]], '', true, true)."</td></tr>";
		if ($totals[$key[2]] != 0){
			$data .= "<tr class='ttl'><td class='right' colspan='4'>".$key[2]."</td><td class='right'>".formatNumber($company_param, $totals[$key[2]], '', true, true)."</td></tr>";
		}
		$data .= "<tr class='ttl'><td class='right' colspan='4'>".$key[3]."</td><td class='right'>".formatNumber($company_param, $totals[$key[3]], '', true, true)."</td></tr>";
		$data .= "<tr class='ttl'><td class='right' colspan='4'>".$key[4]."</td><td class='right'>".formatNumber($company_param, $totals[$key[4]], '', true, true)."</td></tr>";
	} else {
		$data .= "<tr class='ttl'><td class='right' colspan='5'>".$key[0]."</td><td class='right'>".formatNumber($company_param, $totals[$key[0]], '', true, true)."</td></tr>";
		$data .= "<tr class='ttl'><td class='right' colspan='5'>".$key[1]."</td><td class='right'>".formatNumber($company_param, $totals[$key[1]], '', true, true)."</td></tr>";
		if ($totals[$key[2]] != 0){
			$data .= "<tr class='ttl'><td class='right' colspan='5'>".$key[2]."</td><td class='right'>".formatNumber($company_param, $totals[$key[2]], '', true, true)."</td></tr>";
		}
		$data .= "<tr class='ttl'><td class='right' colspan='5'>".$key[3]."</td><td class='right'>".formatNumber($company_param, $totals[$key[3]], '', true, true)."</td></tr>";
		$data .= "<tr class='ttl'><td class='right' colspan='5'>".$key[4]."</td><td class='right'>".formatNumber($company_param, $totals[$key[4]], '', true, true)."</td></tr>";
	}

	$data .= "</table>";
	
	// (G.1) CASSA
	if (!empty($cassaprevidenziale)) {
		$data .= "<div id='notes'>".$notes."</div>";
	}
	
	// (H) NOTES
	if (!empty($notes)) {
		$data .= "<div id='notes'>".$notes."</div>";
	}

	// (I) CLOSE
	$data .= "</div></body></html>";

	$dompdf->loadHtml($data);
	// (Optional) Setup the paper size and orientation
	$dompdf->setPaper('A4', 'portrait');
	// Render the HTML as PDF
	$dompdf->render();
	// Output the generated PDF to Browser
	$dompdf->stream();
}

function formatNumber($company, $value, $empty = '', $decimal = false, $money = false) {
	if (!isset($value)) {
		return $empty;
	} else {
		if ($decimal) {
			switch ($company['numberFormat']) {
				case '#.###,00':
					$number = number_format($value, 2, ',', '.');
					break;
				case '####,00':
					$number = number_format($value, 2, ',', '');
					break;
				case '#,###.00':
					$number = number_format($value, 2, '.', ',');
					break;
				case '####.00':
					$number = number_format($value, 2, '.', '');
					break;
			}
		} else {
			switch ($company['numberFormat']) {
				case '#.###,00':
					$number = number_format($value, 0, ',', '.');
					break;
				case '####,00':
					$number = number_format($value, 0, ',', '');
					break;
				case '*,###.00':
					$number = number_format($value, 0, '.', ',');
					break;
				case '####.00':
					$number = number_format($value, 0, '.', '');
					break;
			}
		}
	}

	if ($money) {
		switch ($company['numberFormat']) {
			case 0:
				$number = $company['currencySymbol'].' '.$number;
				break;
			case 1:
				$number = $number.' '.$company['currencySymbol'];
				break;
		}
	}

	return $number;
}

?>