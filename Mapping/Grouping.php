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

namespace CsvImporter\Mapping;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * How the rows of a file are gathered into products: either a column holds the reference of the
 * parent product, or the reference is generated from the values of some columns.
 */
#[Exclude]
final readonly class Grouping
{
    /**
     * @param list<string> $keyColumns
     */
    public function __construct(
        public ?string $parentColumn,
        public array $keyColumns = [],
        public string $prefix = '',
    ) {
    }

    /**
     * @param array<string, string> $cells the cells of a row, by header
     *
     * @return string|null null when the row names no parent: the product then takes the reference of the combination
     */
    public function parentReferenceOf(array $cells): ?string
    {
        if (null !== $this->parentColumn) {
            $value = trim((string) ($cells[$this->parentColumn] ?? ''));

            return '' === $value ? null : $value;
        }

        $values = array_map(static fn (string $column): string => trim((string) ($cells[$column] ?? '')), $this->keyColumns);

        if ('' === implode('', $values)) {
            return null;
        }

        return $this->prefix.strtoupper(substr(hash('sha256', mb_strtolower(implode("\x1F", $values))), 0, 12));
    }
}
