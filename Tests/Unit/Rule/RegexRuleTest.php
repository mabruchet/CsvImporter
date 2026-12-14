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

namespace CsvImporter\Tests\Unit\Rule;

use CsvImporter\Rule\RegexRule;
use PHPUnit\Framework\TestCase;

final class RegexRuleTest extends TestCase
{
    private string|false $hostLimit;

    protected function setUp(): void
    {
        $this->hostLimit = \ini_get('pcre.backtrack_limit');
    }

    protected function tearDown(): void
    {
        ini_set('pcre.backtrack_limit', (string) $this->hostLimit);
    }

    public function testAPatternThatBacktracksWithoutEndFailsTheLineInsteadOfHoldingTheImport(): void
    {
        ini_set('pcre.backtrack_limit', '1000000');
        $value = str_repeat('a', 16).'b';

        self::assertSame($value, preg_replace('/^(a+)+$/', 'x', $value), 'the host limit lets this value through, the rule must not');

        $outcome = (new RegexRule('A', null, '/^(a+)+$/', 'x'))->apply(['A' => $value], null);

        self::assertNull($outcome->cells);
        self::assertNotNull($outcome->failure);
        self::assertSame('The regular expression could not be applied to the column "%column": %error', $outcome->failure->key);
    }

    public function testTheLimitOfTheHostIsBackOnceTheRuleIsApplied(): void
    {
        ini_set('pcre.backtrack_limit', '500000');

        (new RegexRule('A', null, '/^(a+)+$/', 'x'))->apply(['A' => str_repeat('a', 30).'b'], null);
        self::assertSame('500000', \ini_get('pcre.backtrack_limit'));

        $outcome = (new RegexRule('A', null, '/a/', 'b'))->apply(['A' => 'aa'], null);
        self::assertSame('500000', \ini_get('pcre.backtrack_limit'));
        self::assertSame('bb', $outcome->cells['A'] ?? null);
    }

    public function testALimitLowerThanTheOneOfTheRuleIsNotRaised(): void
    {
        ini_set('pcre.backtrack_limit', '1000');

        $outcome = (new RegexRule('A', null, '/^(a+)+$/', 'x'))->apply(['A' => str_repeat('a', 14).'b'], null);

        self::assertNotNull($outcome->failure);
        self::assertSame('1000', \ini_get('pcre.backtrack_limit'));
    }
}
