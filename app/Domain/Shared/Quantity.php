<?php

namespace App\Domain\Shared;

use InvalidArgumentException;

/** Exact quantities as integer ten-thousandths (decimal(18,4) in the database), without floats. */
final class Quantity
{
    public static function toUnits(string|int|null $quantity): int
    {
        if ($quantity === null || $quantity === '') {
            return 0;
        }
        if (is_int($quantity)) {
            return $quantity * 10000;
        }
        if (! preg_match('/^(-)?(\d+)(?:\.(\d{1,4})0*)?$/', trim($quantity), $m)) {
            throw new InvalidArgumentException("Quantities carry at most four decimal places: {$quantity}");
        }
        $units = (int) $m[2] * 10000 + (int) str_pad($m[3] ?? '0', 4, '0');

        return $m[1] === '-' ? -$units : $units;
    }

    public static function fromUnits(int $units): string
    {
        $sign = $units < 0 ? '-' : '';
        $abs = abs($units);

        return $sign.intdiv($abs, 10000).'.'.str_pad((string) ($abs % 10000), 4, '0', STR_PAD_LEFT);
    }

    /** Human display: trailing zeros trimmed (12.5000 -> 12.5, 40.0000 -> 40). */
    public static function format(string|int|null $quantity): string
    {
        $s = self::fromUnits(self::toUnits(is_int($quantity) ? $quantity : (string) $quantity));

        return rtrim(rtrim($s, '0'), '.');
    }

    public static function isWhole(string $quantity): bool
    {
        return self::toUnits($quantity) % 10000 === 0;
    }
}
