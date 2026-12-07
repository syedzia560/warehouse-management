<?php

namespace Tests\Feature;

use App\Services\DocumentExport;
use Tests\TestCase;

class DocumentExportTest extends TestCase
{
    public function test_spreadsheet_keeps_unicode_and_formula_like_customer_text_as_literal_cells(): void
    {
        $bytes = DocumentExport::xlsx([['Customer', 'Reference'], ['کراچی', '=HYPERLINK("https://example.test")']]);
        $file = tempnam(sys_get_temp_dir(), 'hides-test-export-');
        try {
            file_put_contents($file, $bytes);
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($file, \ZipArchive::CHECKCONS));
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            $xml = simplexml_load_string($sheet);
            $this->assertNotFalse($xml);
            $this->assertStringContainsString('کراچی', $sheet);
            $this->assertStringContainsString('t="inlineStr"', $sheet);
            $this->assertStringNotContainsString('<f>', $sheet);
        } finally {
            unlink($file);
        }
    }

    public function test_pdf_escapes_customer_text_and_has_a_valid_cross_reference_offset(): void
    {
        $pdf = DocumentExport::pdf('Credit note', ['Customer (A) \\ Branch']);
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('Customer \\(A\\) \\\\ Branch', $pdf);
        preg_match('/startxref\n(\d+)\n%%EOF$/', $pdf, $matches);
        $this->assertSame('xref', substr($pdf, (int) $matches[1], 4));
    }
}
