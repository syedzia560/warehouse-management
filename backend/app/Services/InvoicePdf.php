<?php

namespace App\Services;

/** A4 invoice with repeated column headings and a final totals block. */
final class InvoicePdf
{
    private const INK = '0.19 0.14 0.11';
    private const GOLD = '0.48 0.30 0.15';
    private const PAPER = '0.98 0.96 0.92';
    private const WHITE = '1 1 1';

    private array $pages = [];
    private string $stream = '';
    private int $y = 0;

    private function box(int $x, int $y, int $width, int $height, string $color): void
    {
        $this->stream .= "$color rg $x $y $width $height re f\n";
    }

    private function text(int $x, int $y, string $value, int $size = 10, int $font = 1, string $color = self::INK): void
    {
        $value = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::plain($value));
        $this->stream .= "BT $color rg /F$font $size Tf $x $y Td ($value) Tj ET\n";
    }

    private static function plain(string $text): string
    {
        return preg_replace('/[^\x20-\x7E]/', ' ', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text));
    }

    private function right(int $x, string $value, int $width, string $color = self::INK): void
    {
        $size = min(11, (int) floor($width / (0.6 * max(1, strlen($value)))));
        $this->text($x - (int) round(strlen($value) * $size * 0.6), $this->y, $value, $size, 3, $color);
    }

    private function start(string $title, string $ref, string $date, string $status): void
    {
        if ($this->stream !== '') {
            $this->pages[] = $this->stream;
        }
        $this->stream = '';
        $this->box(0, 736, 595, 106, self::INK);
        $this->box(0, 732, 595, 4, '0.78 0.58 0.36');
        $this->text(36, 789, $title, 23, 2, self::WHITE);
        $this->text(36, 760, $ref, 11, 1, self::WHITE);
        $this->text(435, 790, $date, 12, 2, self::WHITE);
        $this->text(435, 762, $status, 10, 2, '1 0.84 0.62');
        $this->y = 704;
    }

    public function render(string $title, string $ref, string $date, string $status, array $details, array $columns, array $items, array $totals, string $footer): string
    {
        $newPage = fn () => $this->start($title, $ref, $date, $status);
        $newPage();
        foreach ($details as $label => $value) {
            if (trim((string) $value) === '') {
                continue;
            }
            foreach (explode("\n", wordwrap(self::plain($value), 48, "\n", true)) as $i => $line) {
                if ($this->y < 105) {
                    $newPage();
                }
                if (! $i) {
                    $this->text(36, $this->y, $label, 9, 2, self::GOLD);
                }
                $this->text(143, $this->y, $line, 10, 1);
                $this->y -= 16;
            }
        }
        $header = function () use ($columns) {
            $this->y -= 18;
            $this->box(36, $this->y - 9, 523, 28, self::GOLD);
            foreach ($columns as $x => $label) {
                $this->text($x, $this->y, $label, 9, 2, self::WHITE);
            }
            $this->y -= 32;
        };
        if ($this->y < 130) {
            $newPage();
        }
        $header();
        foreach ($items as $index => [$description, $qty, $unit, $rate, $amount, $note]) {
            $lines = explode("\n", wordwrap(self::plain($description), 21, "\n", true));
            if ($note !== '') {
                array_push($lines, ...explode("\n", wordwrap(self::plain($note), 55, "\n", true)));
            }
            foreach ($lines as $i => $line) {
                if ($this->y < 76) {
                    $newPage();
                    $header();
                }
                if ($index % 2 === 0) {
                    $this->box(36, $this->y - 5, 523, 15, self::PAPER);
                }
                $this->text(44, $this->y, $line, 9, $i ? 1 : 2);
                if (! $i) {
                    $this->right(307, (string) $qty, 78);
                    $this->right(371, (string) $unit, 58);
                    $this->right(453, (string) $rate, 76);
                    $this->right(550, (string) $amount, 92);
                }
                $this->y -= 15;
            }
            $this->y -= 10;
        }
        if ($this->y < 96 + count($totals) * 23) {
            $newPage();
        }
        $this->y -= 16;
        foreach ($totals as $label => $amount) {
            $last = $label === array_key_last($totals);
            $color = $last ? self::WHITE : self::INK;
            $this->box(258, $this->y - 7, 301, 23, $last ? self::INK : self::PAPER);
            $this->text(269, $this->y, $label, 10, 2, $color);
            $this->right(548, (string) $amount, 132, $color);
            $this->y -= 23;
        }
        $this->pages[] = $this->stream;
        foreach ($this->pages as $i => $stream) {
            $this->stream = $stream;
            $this->box(36, 51, 523, 1, self::GOLD);
            $this->text(36, 33, $footer, 8, 1, self::GOLD);
            $this->text(490, 33, 'Page '.($i + 1).' / '.count($this->pages), 8, 2);
            $this->pages[$i] = $this->stream;
        }

        return DocumentExport::pdfStreams($this->pages);
    }
}
