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

namespace CsvImporter\Rule;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** An exact decimal number: digits and a scale, no float anywhere */
#[Exclude]
final readonly class Decimal
{
    private string $digits;

    private function __construct(public bool $negative, string $digits, public int $scale)
    {
        $this->digits = str_pad(ltrim($digits, '0'), $scale + 1, '0', \STR_PAD_LEFT);
    }

    public static function parse(string $text): self
    {
        if (1 !== preg_match('/^(-)?(\d+)(?:\.(\d+))?$/', $text, $parts)) {
            throw new \InvalidArgumentException('Not a decimal number');
        }

        $fraction = $parts[3] ?? '';

        return new self('-' === $parts[1], $parts[2].$fraction, \strlen($fraction));
    }

    public function multiply(self $other): self
    {
        $left = $this->digits;
        $right = $other->digits;
        $columns = array_fill(0, \strlen($left) + \strlen($right), 0);

        for ($i = \strlen($left) - 1; $i >= 0; --$i) {
            for ($j = \strlen($right) - 1; $j >= 0; --$j) {
                $columns[$i + $j + 1] += (int) $left[$i] * (int) $right[$j];
            }
        }

        for ($k = \count($columns) - 1; $k > 0; --$k) {
            $columns[$k - 1] += intdiv($columns[$k], 10);
            $columns[$k] %= 10;
        }

        return new self($this->negative !== $other->negative, implode('', $columns), $this->scale + $other->scale);
    }

    /** Multiplies by ten to the power of the given places (negative divides) */
    public function movePoint(int $places): self
    {
        $scale = $this->scale - $places;

        return $scale < 0
            ? new self($this->negative, $this->digits.str_repeat('0', -$scale), 0)
            : new self($this->negative, $this->digits, $scale);
    }

    public function roundHalfUp(int $places): self
    {
        if ($this->scale <= $places) {
            return $this;
        }

        $dropped = $this->scale - $places;
        $kept = substr($this->digits, 0, -$dropped);

        if ((int) $this->digits[\strlen($this->digits) - $dropped] >= 5) {
            $kept = self::increment($kept);
        }

        return new self($this->negative, $kept, $places);
    }

    public function integerPart(): string
    {
        return substr($this->digits, 0, \strlen($this->digits) - $this->scale);
    }

    public function fractionPart(): string
    {
        return 0 === $this->scale ? '' : substr($this->digits, -$this->scale);
    }

    public function isZero(): bool
    {
        return 1 !== preg_match('/[1-9]/', $this->digits);
    }

    /** Smallest number not below this one whose fraction is the ending (a fraction below one, as digits) */
    public function roundUpToEnding(string $endingFraction): string
    {
        $width = max($this->scale, \strlen($endingFraction));
        $integer = $this->integerPart();

        if (str_pad($this->fractionPart(), $width, '0') > str_pad($endingFraction, $width, '0')) {
            $integer = self::increment($integer);
        }

        return '' === $endingFraction ? $integer : $integer.'.'.$endingFraction;
    }

    /** Plain text with a dot, padded to at least the given decimals, or with trailing zeros dropped when null */
    public function format(?int $decimals): string
    {
        $fraction = $this->fractionPart();

        if (null === $decimals) {
            $fraction = rtrim($fraction, '0');
        } else {
            $fraction = str_pad($fraction, $decimals, '0');
        }

        $sign = $this->negative && !$this->isZero() ? '-' : '';

        return $sign.$this->integerPart().('' === $fraction ? '' : '.'.$fraction);
    }

    private static function increment(string $digits): string
    {
        for ($i = \strlen($digits) - 1; $i >= 0; --$i) {
            if ('9' !== $digits[$i]) {
                $digits[$i] = (string) ((int) $digits[$i] + 1);

                return $digits;
            }

            $digits[$i] = '0';
        }

        return '1'.$digits;
    }
}
