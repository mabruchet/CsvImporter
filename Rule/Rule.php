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

interface Rule
{
    /**
     * @param array<string, string> $cells
     */
    public function apply(array $cells, ?string $decimalSeparator): RuleOutcome;

    /** The column the rule reads */
    public function column(): string;

    /** The column the rule writes */
    public function output(): string;

    /** False for a rule that writes without reading */
    public function readsColumn(): bool;
}
