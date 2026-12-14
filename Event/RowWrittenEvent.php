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

namespace CsvImporter\Event;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched inside the transaction of a created or updated row, after its writes and
 * before its commit: a listener that throws rolls the row back. Never dispatched
 * during a simulation, nor for an unchanged, skipped or failed row.
 */
#[Exclude]
final class RowWrittenEvent extends Event
{
    /**
     * @param array<string, string>                                                      $cells
     * @param list<array{field: string, name: ?string, locale: ?string, value: ?string}> $writtenFields
     */
    public function __construct(
        public readonly int $jobId,
        public readonly int $profileId,
        public readonly int $lineNumber,
        public readonly int $productId,
        public readonly int $productSaleElementsId,
        public readonly bool $productCreated,
        public readonly array $cells,
        public readonly array $writtenFields,
    ) {
    }
}
