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

#[Exclude]
final readonly class RuleSet
{
    /**
     * @param list<Rule> $rules
     */
    public function __construct(private array $rules)
    {
    }

    public function isEmpty(): bool
    {
        return [] === $this->rules;
    }

    /**
     * @param array<string, string> $cells
     */
    public function apply(array $cells, ?string $decimalSeparator): RuleOutcome
    {
        foreach ($this->rules as $rule) {
            $outcome = $rule->apply($cells, $decimalSeparator);

            if (null === $outcome->cells) {
                return $outcome;
            }

            $cells = $outcome->cells;
        }

        return RuleOutcome::applied($cells);
    }

    /**
     * Columns a rule creates: the first mention of the column in the set is a write (a target or a fixed value), not a read of the file.
     *
     * @return list<string>
     */
    public function producedColumns(): array
    {
        $known = [];
        $produced = [];

        foreach ($this->rules as $rule) {
            if ($rule->readsColumn()) {
                $known[$rule->column()] = true;
            }

            $output = $rule->output();

            if (!isset($known[$output]) && ($output !== $rule->column() || !$rule->readsColumn())) {
                $produced[$output] = true;
            }

            $known[$output] = true;
        }

        return array_map('strval', array_keys($produced));
    }

    /**
     * @param list<array<string, string>> $rows
     *
     * @return list<string>
     */
    public function trySample(array $rows, ?string $decimalSeparator): array
    {
        $problems = [];

        foreach (array_values($rows) as $position => $row) {
            $failure = $this->apply($row, $decimalSeparator)->failure;

            if (null !== $failure) {
                $problems[] = \sprintf('Sample line %d: %s', $position + 1, strtr($failure->key, $failure->parameters));
            }
        }

        return $problems;
    }
}
