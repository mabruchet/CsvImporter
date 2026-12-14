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

final readonly class CaseRule extends ColumnRule
{
    /** @var array<string, string> */
    private array $kept;

    /**
     * @param list<string> $keep
     */
    public function __construct(string $column, ?string $target, array $keep)
    {
        parent::__construct($column, $target);

        $kept = [];

        foreach ($keep as $word) {
            $kept[mb_strtolower($word)] = $word;
        }

        $this->kept = $kept;
    }

    public function apply(array $cells, ?string $decimalSeparator): RuleOutcome
    {
        $value = $cells[$this->column()] ?? null;

        if (null === $value || '' === trim($value)) {
            return RuleOutcome::applied($cells);
        }

        $pieces = preg_split('/([ \-])/u', $value, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY);

        if (false === $pieces) {
            return RuleOutcome::applied($cells);
        }

        $first = true;

        foreach ($pieces as $position => $piece) {
            if (' ' === $piece || '-' === $piece) {
                continue;
            }

            $lower = mb_strtolower($piece);
            $pieces[$position] = $this->kept[$lower] ?? ($first ? mb_strtoupper(mb_substr($lower, 0, 1)).mb_substr($lower, 1) : $lower);
            $first = false;
        }

        return RuleOutcome::applied($this->written($cells, implode('', $pieces)));
    }
}
