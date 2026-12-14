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

namespace CsvImporter\Lookup;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A reference of the catalog a row names. Planned means it does not exist yet; when it carries a
 * key the lookup has not created it either, and only creates it once the importer asks to.
 */
#[Exclude]
final readonly class Resolved
{
    public function __construct(
        public ?int $id,
        public bool $planned,
        public ?string $deferred = null,
    ) {
    }
}
