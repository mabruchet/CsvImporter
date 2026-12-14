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

use CsvImporter\Report\ReportMessage;

final readonly class FilterRule extends ColumnRule
{
    /** @var list<string> */
    private array $values;

    /**
     * @param list<string> $values
     */
    public function __construct(string $column, array $values, private bool $keepListed, private string $reason)
    {
        parent::__construct($column, null);

        $this->values = array_map(static fn (string $value): string => mb_strtolower(trim($value)), $values);
    }

    public function apply(array $cells, ?string $decimalSeparator): RuleOutcome
    {
        $listed = \in_array(mb_strtolower(trim($cells[$this->column()] ?? '')), $this->values, true);

        return $listed === $this->keepListed
            ? RuleOutcome::applied($cells)
            : RuleOutcome::skipped(new ReportMessage('The line was left out by a filter: %reason', ['%reason' => $this->reason]));
    }
}
