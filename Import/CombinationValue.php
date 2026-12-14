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

use CsvImporter\Lookup\Resolved;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One value of the combination a row describes: the attribute, its value, and the text that named it.
 */
#[Exclude]
final readonly class CombinationValue
{
    public function __construct(
        public string $name,
        public Resolved $attribute,
        public Resolved $value,
        public string $title,
    ) {
    }

    public function exists(): bool
    {
        return !$this->attribute->planned && !$this->value->planned;
    }
}
