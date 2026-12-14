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

final readonly class MapRule extends ColumnRule
{
    /** @var array<string, string> */
    private array $folded;

    /**
     * @param array<string, string> $values
     */
    public function __construct(string $column, ?string $target, private array $values)
    {
        parent::__construct($column, $target);

        $folded = [];

        foreach ($values as $from => $to) {
            $folded[mb_strtolower(trim((string) $from))] ??= $to;
        }

        $this->folded = $folded;
    }

    public function apply(array $cells, ?string $decimalSeparator): RuleOutcome
    {
        $value = $cells[$this->column()] ?? null;

        if (null === $value) {
            return RuleOutcome::applied($cells);
        }

        $mapped = $this->values[trim($value)] ?? $this->folded[mb_strtolower(trim($value))] ?? null;

        return RuleOutcome::applied(null === $mapped ? $cells : $this->written($cells, $mapped));
    }
}
