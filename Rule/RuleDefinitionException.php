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
final class RuleDefinitionException extends \InvalidArgumentException
{
    public function __construct(public readonly int $ruleIndex, string $problem)
    {
        parent::__construct(\sprintf('Rule %d: %s', $ruleIndex + 1, $problem));
    }
}
