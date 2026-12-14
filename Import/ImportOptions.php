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

namespace CsvImporter\Import;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ImportOptions
{
    public function __construct(
        public ImportMode $mode,
        public bool $dryRun,
        public string $locale,
        public int $currencyId,
        public ?string $decimalSeparator = null,
        public bool $createMissingReferences = true,
        public int $jobId = 0,
        public int $profileId = 0,
        public bool $guessWhenSeparatorRefuses = false,
    ) {
    }
}
