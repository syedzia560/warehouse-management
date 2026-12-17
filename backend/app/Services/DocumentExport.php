<?php

namespace App\Services;

/** Small dependency-free exports. Explicit text cells prevent spreadsheet formulas. */
class DocumentExport
{
    public static function pdf(string $title, array $rows): string
    {
        $lines = [$title, 'Generated '.now()->timezone('Asia/Dubai')->format('Y-m-d H:i').' Asia/Dubai', ''];
        foreach ($rows as $row) {
            $text = is_array($row) ? implode(' | ', array_map(fn ($v) => (string) $v, $row)) : (string) $row;
            foreach (explode("\n", wordwrap($text, 105, "\n", true)) as $line) {
                $lines[] = $line;
            }
        }
        $pages = array_chunk($lines, 48);
        $streams = [];
        foreach ($pages as $page) {
            $stream = "BT /F1 10 Tf 42 800 Td 15 TL\n";
            foreach ($page as $line) {
                $line = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $line);
                $line = preg_replace('/[^\x20-\x7E]/', ' ', $line);
                $stream .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line).") Tj T*\n";
            }$stream .= 'ET';
            $streams[] = $stream;
        }

        return self::pdfStreams($streams);
    }

    public static function pdfStreams(array $streams): string
    {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $kids = [];
        $next = 6;
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>';
        foreach ($streams as $stream) {
            $id = $next++;
            $streamId = $next++;
            $kids[] = "$id 0 R";
            $objects[$id] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents $streamId 0 R >>";
            $objects[$streamId] = '<< /Length '.strlen($stream).">>\nstream\n".$stream."\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ', $kids).'] >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $value) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$value\nendobj\n";
        }
        $start = strlen($pdf);
        $pdf .= "xref\n0 ".count($offsets)."\n0000000000 65535 f \n";
        for ($i = 1; $i < count($offsets); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        return $pdf.'trailer << /Size '.count($offsets)." /Root 1 0 R >>\nstartxref\n$start\n%%EOF";
    }

    public static function xlsx(array $rows): string
    {
        $escape = fn ($s) => htmlspecialchars((string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $xml = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $i => $row) {
            $xml .= '<row r="'.($i + 1).'">';
            foreach (array_values($row) as $cell) {
                $xml .= '<c t="inlineStr"><is><t xml:space="preserve">'.$escape($cell).'</t></is></c>';
            }$xml .= '</row>';
        }$xml .= '</sheetData></worksheet>';
        $path = tempnam(sys_get_temp_dir(), 'hides-xlsx-');
        $zip = new \ZipArchive;
        try {
            if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Cannot create spreadsheet.');
            }
            $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Warehouse Management" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
            $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
            $zip->close();

            return file_get_contents($path);
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }
}
