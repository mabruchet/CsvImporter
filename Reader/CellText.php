<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace CsvImporter\Reader;

/**
 * The text a spreadsheet cell stands for, written the way an import expects it: no scientific notation,
 * no digit lost, dates in ISO form. A number is written with the decimal separator of the import when it has one,
 * and padded with zeros to the width of a number format such as 00000000, as the spreadsheet displays it.
 */
final class CellText
{
    private const SIGNIFICANT_DIGITS = 15;

    public static function of(bool|\DateInterval|\DateTimeInterface|float|int|string|null $value, ?string $decimalSeparator = null, ?int $zeroPaddedWidth = null): string
    {
        return match (true) {
            null === $value => '',
            \is_bool($value) => $value ? '1' : '0',
            \is_int($value) => self::padded((string) $value, $zeroPaddedWidth),
            \is_float($value) => self::padded(self::separated(self::decimal($value), $decimalSeparator), $zeroPaddedWidth),
            $value instanceof \DateTimeInterface => self::date($value),
            $value instanceof \DateInterval => self::duration($value),
            default => $value,
        };
    }

    private static function separated(string $number, ?string $decimalSeparator): string
    {
        return null === $decimalSeparator || '.' === $decimalSeparator ? $number : str_replace('.', $decimalSeparator, $number);
    }

    private static function padded(string $number, ?int $width): string
    {
        if (null === $width || 1 !== preg_match('/^(-?)(\d+)$/', $number, $match)) {
            return $number;
        }

        return $match[1].str_pad($match[2], $width, '0', \STR_PAD_LEFT);
    }

    private static function decimal(float $value): string
    {
        if (!is_finite($value)) {
            return '';
        }

        if (floor($value) === $value && abs($value) < 1.0E+15) {
            return (string) (int) $value;
        }

        $text = \sprintf('%.'.self::SIGNIFICANT_DIGITS.'G', $value);

        return str_contains($text, 'E') ? self::expand($text) : $text;
    }

    private static function expand(string $scientific): string
    {
        [$mantissa, $exponent] = explode('E', $scientific);
        $sign = str_starts_with($mantissa, '-') ? '-' : '';
        [$integer, $fraction] = array_pad(explode('.', ltrim($mantissa, '-')), 2, '');
        $digits = $integer.$fraction;
        $point = \strlen($integer) + (int) $exponent;

        if ($point <= 0) {
            $plain = '0.'.str_repeat('0', -$point).$digits;
        } elseif ($point >= \strlen($digits)) {
            $plain = $digits.str_repeat('0', $point - \strlen($digits));
        } else {
            $plain = substr($digits, 0, $point).'.'.substr($digits, $point);
        }

        return $sign.(str_contains($plain, '.') ? rtrim(rtrim($plain, '0'), '.') : $plain);
    }

    private static function date(\DateTimeInterface $value): string
    {
        $time = $value->format('H:i:s');

        if (\in_array($value->format('Y-m-d'), ['1899-12-30', '1904-01-01'], true)) {
            return $time;
        }

        return '00:00:00' === $time ? $value->format('Y-m-d') : $value->format('Y-m-d H:i:s');
    }

    private static function duration(\DateInterval $value): string
    {
        return \sprintf('%s%d:%02d:%02d', 1 === $value->invert ? '-' : '', $value->d * 24 + $value->h, $value->i, $value->s);
    }
}
