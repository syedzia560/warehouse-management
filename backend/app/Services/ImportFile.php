<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class ImportFile
{
    public static function read(UploadedFile $file, array $headers): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['file' => $message]);
        if (strtolower($file->getClientOriginalExtension()) === 'xlsx') {
            $zip = new \ZipArchive;
            if ($zip->open($file->getRealPath(), \ZipArchive::CHECKCONS) !== true) {
                $fail('Invalid XLSX archive.');
            }
            try {
                $total = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = $zip->statIndex($i);
                    $total += $entry['size'];
                    if ($total > 10 * 1024 * 1024) {
                        $fail('Expanded workbook exceeds 10 MB.');
                    }
                }
                $parse = function (string|false $xml) use ($fail) {
                    if ($xml === false || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                        $fail('Workbook XML or external entities are not allowed.');
                    }
                    $previous = libxml_use_internal_errors(true);
                    try {
                        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
                        if (! $doc) {
                            $fail('Invalid workbook XML.');
                        }

                        return $doc;
                    } finally {
                        libxml_clear_errors();
                        libxml_use_internal_errors($previous);
                    }
                };
                $shared = [];
                $strings = $zip->getFromName('xl/sharedStrings.xml');
                if ($strings !== false) {
                    foreach ($parse($strings)->xpath('//*[local-name()="si"]') as $item) {
                        $value = '';
                        foreach ($item->xpath('.//*[local-name()="t"]') as $text) {
                            $value .= (string) $text;
                        }$shared[] = $value;
                    }
                }
                $sheet = $parse($zip->getFromName('xl/worksheets/sheet1.xml'));
                $rows = [];
                foreach ($sheet->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
                    $cells = [];
                    $nextColumn = 0;
                    foreach ($row->xpath('./*[local-name()="c"]') as $cell) {
                        if ($cell->xpath('./*[local-name()="f"]')) {
                            $fail('Remove formulas before importing.');
                        }
                        $reference = (string) $cell['r'];
                        if ($reference === '') {
                            $column = $nextColumn;
                        } else {
                            preg_match('/^([A-Z]+)[0-9]+$/', $reference, $match);
                            if (! $match) {
                                $fail('Workbook has an invalid cell address.');
                            }
                            $column = 0;
                            foreach (str_split($match[1]) as $letter) {
                                $column = $column * 26 + ord($letter) - 64;
                            }$column--;
                        }
                        $nextColumn = $column + 1;
                        if ($column >= count($headers)) {
                            $fail('Workbook contains unexpected columns.');
                        }
                        $values = $cell->xpath('./*[local-name()="v"]');
                        $value = (string) ($values[0] ?? '');
                        if ((string) $cell['t'] === 's') {
                            $value = $shared[(int) $value] ?? '';
                        }
                        if ((string) $cell['t'] === 'inlineStr') {
                            $value = '';
                            foreach ($cell->xpath('.//*[local-name()="t"]') as $text) {
                                $value .= (string) $text;
                            }
                        }
                        $cells[$column] = $value;
                    }
                    $full = array_fill(0, count($headers), '');
                    foreach ($cells as $column => $value) {
                        $full[$column] = $value;
                    }
                    $rows[] = $full;
                    if (count($rows) > 501) {
                        $fail('Import at most 500 records per file.');
                    }
                }
            } finally {
                $zip->close();
            }
        } else {
            $handle = fopen($file->getRealPath(), 'rb');
            $rows = [];
            try {
                while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    if ($row === [null]) {
                        continue;
                    }$rows[] = $row;
                    if (count($rows) > 501) {
                        $fail('Import at most 500 records per file.');
                    }
                }
            } finally {
                fclose($handle);
            }
        }
        if (count($rows) < 2) {
            $fail('Include a header and at least one record.');
        }
        $actual = array_map(fn ($v) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $v)), array_shift($rows));
        // Sparse XLSX cells are expanded to the template width; header ordering stays explicit.
        if ($actual !== $headers) {
            $fail('Headers must match the downloaded template exactly, in order.');
        }
        $result = [];
        foreach ($rows as $index => $row) {
            if (count($row) !== count($headers)) {
                $fail('Row '.($index + 2).' has a different number of columns.');
            }
            if (! array_filter($row, fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            foreach ($row as $value) {
                if (! mb_check_encoding((string) $value, 'UTF-8') || strlen((string) $value) > 10000) {
                    $fail('Use UTF-8 text and cells shorter than 10,000 bytes.');
                }
            }
            $result[] = array_combine($headers, array_map(fn ($v) => trim((string) $v) === '' ? null : trim((string) $v), $row));
        }
        if (! $result) {
            $fail('No records found.');
        }

        return $result;
    }
}
