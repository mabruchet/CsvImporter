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

use CsvImporter\Parsing\NumberParser;
use CsvImporter\Report\ReportMessage;

final readonly class UnitRule extends NumericRule
{
    /** Power of ten of each unit, per family, against the smallest unit of the family */
    private const FAMILIES = [
        'mass' => ['mg' => 0, 'g' => 3, 'kg' => 6],
        'length' => ['mm' => 0, 'cm' => 1, 'm' => 3],
        'volume' => ['ml' => 0, 'cl' => 1, 'l' => 3],
    ];

    public function __construct(string $column, ?string $target, NumberParser $numberParser, private string $from, private string $to)
    {
        parent::__construct($column, $target, $numberParser);
    }

    /** The family both units belong to, or null when they are unknown or of different families */
    public static function familyOf(string $from, string $to): ?string
    {
        foreach (self::FAMILIES as $family => $units) {
            if (isset($units[$from], $units[$to])) {
                return $family;
            }
        }

        return null;
    }

    protected function transform(Decimal $number): string|ReportMessage
    {
        $units = self::FAMILIES[self::familyOf($this->from, $this->to)];

        return $number->movePoint($units[$this->from] - $units[$this->to])->format(null);
    }
}
