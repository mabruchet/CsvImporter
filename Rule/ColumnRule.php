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

abstract readonly class ColumnRule implements Rule
{
    public function __construct(
        private string $column,
        private ?string $target = null,
    ) {
    }

    public function column(): string
    {
        return $this->column;
    }

    public function output(): string
    {
        return $this->target ?? $this->column;
    }

    public function readsColumn(): bool
    {
        return true;
    }

    /**
     * @param array<string, string> $cells
     *
     * @return array<string, string>
     */
    protected function written(array $cells, string $value): array
    {
        $cells[$this->output()] = $value;

        return $cells;
    }
}
