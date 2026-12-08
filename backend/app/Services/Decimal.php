<?php

namespace App\Services;

class Decimal
{
    public static function money(string|int|float $n): string
    {
        return bcadd((string) $n, bccomp((string) $n, '0', 12) < 0 ? '-0.005' : '0.005', 2);
    }

    public static function multiply(string|int|float $a, string|int|float $b): string
    {
        return self::money(bcmul((string) $a, (string) $b, 12));
    }

    public static function ratio(string|int|float $value, string|int|float $part, string|int|float $whole): string
    {
        return self::money(bcdiv(bcmul((string) $value, (string) $part, 12), (string) $whole, 12));
    }

    public static function sum(iterable $values, int $scale = 2): string
    {
        $sum = '0';
        foreach ($values as $v) {
            $sum = bcadd($sum, (string) $v, $scale);
        }

        return $sum;
    }

    public static function allocate(string $total, array $weights): array
    {
        $sum = self::sum($weights, 3);
        if (bccomp($sum, '0', 3) <= 0) {
            return array_fill(0, count($weights), '0.00');
        }
        $remaining = $total;
        $result = [];
        $remainingWeight = $sum;
        foreach ($weights as $i => $w) {
            $amount = bccomp((string) $w, '0', 3) === 0 ? '0.00' : (bccomp((string) $w, $remainingWeight, 3) === 0 ? $remaining : self::ratio($remaining, $w, $remainingWeight));
            $result[] = $amount;
            $remaining = bcsub($remaining, $amount, 2);
            $remainingWeight = bcsub($remainingWeight, (string) $w, 3);
        }

        return $result;
    }
}
