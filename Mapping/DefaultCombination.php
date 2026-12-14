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
 * Which combination of a product is the default one: the one whose value of the attribute comes
 * first in the preferred list.
 */
#[Exclude]
final readonly class DefaultCombination
{
    /**
     * @param list<string> $preferred
     */
    public function __construct(
        public string $attribute,
        public array $preferred,
    ) {
    }

    /**
     * The position in the preferred list, case apart; a value that is not listed comes after all the listed ones.
     */
    public function rankOf(string $value): int
    {
        $wanted = mb_strtolower(trim($value));

        foreach ($this->preferred as $rank => $preferred) {
            if (mb_strtolower(trim($preferred)) === $wanted) {
                return $rank;
            }
        }

        return \count($this->preferred);
    }
}
