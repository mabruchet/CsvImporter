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

use CsvImporter\Parsing\InvalidNumberException;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Report\ReportMessage;

abstract readonly class NumericRule extends ColumnRule
{
    public function __construct(string $column, ?string $target, private NumberParser $numberParser)
    {
        parent::__construct($column, $target);
    }

    public function apply(array $cells, ?string $decimalSeparator): RuleOutcome
    {
        $raw = $cells[$this->column()] ?? null;

        if (null === $raw || '' === trim($raw)) {
            return RuleOutcome::applied($cells);
        }

        try {
            $number = Decimal::parse($this->numberParser->parse($raw, $decimalSeparator));
        } catch (InvalidNumberException $invalidNumber) {
            return RuleOutcome::failed(new ReportMessage($invalidNumber->getMessage(), $invalidNumber->parameters + ['%column' => $this->column()]));
        }

        $result = $this->transform($number);

        if ($result instanceof ReportMessage) {
            return RuleOutcome::failed($result);
        }

        return RuleOutcome::applied($this->written($cells, null === $decimalSeparator ? $result : str_replace('.', $decimalSeparator, $result)));
    }

    /** The new value written with a dot, or the failure */
    abstract protected function transform(Decimal $number): string|ReportMessage;
}
