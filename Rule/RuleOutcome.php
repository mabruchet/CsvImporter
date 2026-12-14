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
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class RuleOutcome
{
    /**
     * @param array<string, string>|null $cells
     */
    private function __construct(
        public ?array $cells,
        public ?ReportMessage $skipReason,
        public ?ReportMessage $failure,
    ) {
    }

    /**
     * @param array<string, string> $cells
     */
    public static function applied(array $cells): self
    {
        return new self($cells, null, null);
    }

    public static function skipped(ReportMessage $reason): self
    {
        return new self(null, $reason, null);
    }

    public static function failed(ReportMessage $failure): self
    {
        return new self(null, null, $failure);
    }
}
