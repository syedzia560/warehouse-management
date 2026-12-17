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

    public function test_invoice_repeats_headers_and_prints_totals_once(): void
    {
        $pdf = (new \App\Services\InvoicePdf)->render('INVOICE', 'INV-1', '2026-12-17', 'PAID',
            ['BILL TO' => 'Customer (A)'], [44 => 'ITEM'],
            array_fill(0, 50, ['Skins', '4', 'piece', '25.00', '100.00', str_repeat('Long note ', 18)]),
            ['Balance due' => '0.00'], 'AED');
        $this->assertGreaterThan(1, substr_count($pdf, '(ITEM)'));
        $this->assertSame(50, substr_count($pdf, '(Skins)'));
        $this->assertSame(1, substr_count($pdf, '(Balance due)'));
        $this->assertStringContainsString('Customer \(A\)', $pdf);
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
