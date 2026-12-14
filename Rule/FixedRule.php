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

final readonly class FixedRule extends ColumnRule
{
    public function __construct(string $column, ?string $target, private string $value)
    {
        parent::__construct($column, $target);
    }

    public function apply(array $cells, ?string $decimalSeparator): RuleOutcome
    {
        return RuleOutcome::applied($this->written($cells, $this->value));
    }

    public function readsColumn(): bool
    {
        return false;
    }
}
