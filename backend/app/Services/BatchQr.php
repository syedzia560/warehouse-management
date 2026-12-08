<?php

namespace App\Services;

/** Fixed version 2, level L, byte mode, mask 0. Payloads stay on this server. */
class BatchQr
{
    public static function svg(string $payload): string
    {
        if (strlen($payload) > 32) {
            throw new \InvalidArgumentException('QR payload exceeds 32 bytes.');
        }
        $bits = '0100'.sprintf('%08b', strlen($payload));
        foreach (unpack('C*', $payload) as $b) {
            $bits .= sprintf('%08b', $b);
        }
        $bits .= str_repeat('0', min(4, 272 - strlen($bits)));
        while (strlen($bits) % 8) {
            $bits .= '0';
        }
        $data = [];
        foreach (str_split($bits, 8) as $b) {
            $data[] = bindec($b);
        }
        for ($i = 0; count($data) < 34; $i++) {
            $data[] = $i % 2 === 0 ? 0xEC : 0x11;
        }
        $divisor = array_fill(0, 10, 0);
        $divisor[9] = 1;
        $root = 1;
        for ($i = 0; $i < 10; $i++) {
            for ($j = 0; $j < 10; $j++) {
                $divisor[$j] = self::multiply($divisor[$j], $root);
                if ($j + 1 < 10) {
                    $divisor[$j] ^= $divisor[$j + 1];
                }
            }$root = self::multiply($root, 2);
        }
        $ecc = array_fill(0, 10, 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($ecc);
            $ecc[] = 0;
            foreach ($divisor as $i => $d) {
                $ecc[$i] ^= self::multiply($d, $factor);
            }
        }
        $stream = '';
        foreach ([...$data, ...$ecc] as $b) {
            $stream .= sprintf('%08b', $b);
        }
        $size = 25;
        $matrix = array_fill(0, $size, array_fill(0, $size, false));
        $reserved = $matrix;
        $set = function (int $x, int $y, bool $dark) use (&$matrix, &$reserved, $size) {
            if ($x >= 0 && $y >= 0 && $x < $size && $y < $size) {
                $matrix[$y][$x] = $dark;
                $reserved[$y][$x] = true;
            }
        };
        foreach ([[3, 3], [21, 3], [3, 21]] as [$cx,$cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $dist = max(abs($dx), abs($dy));
                    $set($cx + $dx, $cy + $dy, $dist !== 2 && $dist !== 4);
                }
            }
        }
        for ($i = 8; $i < 17; $i++) {
            $set($i, 6, $i % 2 === 0);
            $set(6, $i, $i % 2 === 0);
        }
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $set(18 + $dx, 18 + $dy, max(abs($dx), abs($dy)) !== 1);
            }
        }
        $format = 0x77C4;
        for ($i = 0; $i <= 5; $i++) {
            $set(8, $i, (bool) (($format >> $i) & 1));
        }
        $set(8, 7, (bool) (($format >> 6) & 1));
        $set(8, 8, (bool) (($format >> 7) & 1));
        $set(7, 8, (bool) (($format >> 8) & 1));
        for ($i = 9; $i < 15; $i++) {
            $set(14 - $i, 8, (bool) (($format >> $i) & 1));
        }
        for ($i = 0; $i < 8; $i++) {
            $set($size - 1 - $i, 8, (bool) (($format >> $i) & 1));
        }
        for ($i = 8; $i < 15; $i++) {
            $set(8, $size - 15 + $i, (bool) (($format >> $i) & 1));
        }$set(8, $size - 8, true);
        $index = 0;
        $up = true;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }for ($v = 0; $v < $size; $v++) {
                $y = $up ? $size - 1 - $v : $v;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if (! $reserved[$y][$x]) {
                        $dark = $index < strlen($stream) && $stream[$index] === '1';
                        $index++;
                        $matrix[$y][$x] = $dark ^ (($x + $y) % 2 === 0);
                    }
                }
            }$up = ! $up;
        }
        $path = '';
        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $path .= 'M'.($x + 4).' '.($y + 4).'h1v1h-1z';
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 33 33" shape-rendering="crispEdges"><rect width="33" height="33" fill="white"/><path d="'.$path.'" fill="black"/></svg>';
    }

    private static function multiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z;
    }
}
