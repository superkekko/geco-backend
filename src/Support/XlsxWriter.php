<?php

declare(strict_types=1);

namespace Geco\Support;

/**
 * Generatore minimale di file .xlsx (Office Open XML) senza dipendenze esterne:
 * solo ext-zip. Supporta più fogli, stringhe, numeri, intestazione in grassetto,
 * larghezza colonne automatica e riga di intestazione bloccata.
 *
 * Uso: (new XlsxWriter())->addSheet('Nome', [['Col A','Col B'], ['x', 1.5]])->toString();
 * La prima riga di ogni foglio è l'intestazione. I valori numerici (int/float)
 * restano numeri in Excel; tutto il resto viene scritto come testo.
 */
final class XlsxWriter
{
    /** @var array<int, array{name:string, rows:array<int,array<int,mixed>>}> */
    private array $sheets = [];

    public function addSheet(string $name, array $rows): self
    {
        $this->sheets[] = ['name' => $this->sheetName($name, count($this->sheets) + 1), 'rows' => $rows];
        return $this;
    }

    public function toString(): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Estensione PHP zip mancante');
        }
        if ($this->sheets === []) {
            $this->addSheet('Sheet1', [[]]);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Impossibile creare il file xlsx');
        }

        $types = '';
        $wbSheets = '';
        $wbRels = '';
        foreach ($this->sheets as $i => $sheet) {
            $n = $i + 1;
            $types   .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $wbSheets .= '<sheet name="' . $this->esc($sheet['name']) . "\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
            $wbRels  .= "<Relationship Id=\"rId{$n}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
            $zip->addFromString("xl/worksheets/sheet{$n}.xml", $this->sheetXml($sheet['rows']));
        }
        $styleRel = 'rId' . (count($this->sheets) + 1);
        $wbRels  .= "<Relationship Id=\"{$styleRel}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/>";

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $zip->addFromString('[Content_Types].xml', $xml
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $types . '</Types>');
        $zip->addFromString('_rels/.rels', $xml
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', $xml
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . "<sheets>{$wbSheets}</sheets></workbook>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', $xml
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels . '</Relationships>');
        $zip->addFromString('xl/styles.xml', $xml
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE8EDF3"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');
        $zip->close();

        $data = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $data;
    }

    private function sheetXml(array $rows): string
    {
        $widths = [];
        $out = '';
        foreach (array_values($rows) as $r => $row) {
            $out .= '<row r="' . ($r + 1) . '">';
            foreach (array_values($row) as $c => $val) {
                if ($val === null || $val === '') {
                    continue;
                }
                $ref   = $this->col($c) . ($r + 1);
                $style = $r === 0 ? ' s="1"' : '';
                if (is_int($val) || is_float($val)) {
                    $out .= "<c r=\"{$ref}\"{$style}><v>" . (is_float($val) ? rtrim(rtrim(sprintf('%.6F', $val), '0'), '.') : $val) . '</v></c>';
                    $len = strlen((string) $val);
                } else {
                    $text = $this->esc((string) $val);
                    // Evita che Excel interpreti il testo come formula (CSV/formula injection)
                    if (isset($text[0]) && in_array($text[0], ['=', '+', '-', '@'], true)) {
                        $text = "'" . $text;
                    }
                    $out .= "<c r=\"{$ref}\" t=\"inlineStr\"{$style}><is><t xml:space=\"preserve\">{$text}</t></is></c>";
                    $len = mb_strlen((string) $val);
                }
                $widths[$c] = max($widths[$c] ?? 8, min(60, $len + 2));
            }
            $out .= '</row>';
        }

        $cols = '';
        ksort($widths);
        foreach ($widths as $c => $w) {
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . "\" width=\"{$w}\" customWidth=\"1\"/>";
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . ($cols !== '' ? "<cols>{$cols}</cols>" : '')
            . "<sheetData>{$out}</sheetData></worksheet>";
    }

    private function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }

    private function esc(string $v): string
    {
        // Rimuove i caratteri di controllo non ammessi in XML 1.0
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v) ?? '';
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function sheetName(string $name, int $n): string
    {
        $name = trim(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name) ?? '');
        $name = mb_substr($name, 0, 31);
        return $name !== '' ? $name : "Sheet{$n}";
    }
}
