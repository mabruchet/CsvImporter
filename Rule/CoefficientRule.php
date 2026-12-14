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

final readonly class CoefficientRule extends NumericRule
{
    public function __construct(
        string $column,
        ?string $target,
        NumberParser $numberParser,
        private Decimal $factor,
        private ?string $endingFraction,
        private int $decimals,
    ) {
        parent::__construct($column, $target, $numberParser);
    }

    protected function transform(Decimal $number): string|ReportMessage
    {
        $product = $number->multiply($this->factor);

        if (null === $this->endingFraction) {
            return $product->roundHalfUp($this->decimals)->format($this->decimals);
        }

        if ($product->negative && !$product->isZero()) {
            return new ReportMessage('The column "%column" cannot hold a negative number', ['%column' => $this->column()]);
        }

        return $product->roundUpToEnding($this->endingFraction);
    }
}
