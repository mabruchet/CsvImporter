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

namespace CsvImporter\Tests\Unit\Import;

use CsvImporter\Import\RuleValidator;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Rule\RuleSetFactory;
use PHPUnit\Framework\TestCase;

final class RuleValidatorTest extends TestCase
{
    private function mapping(array $rules): ImportMapping
    {
        return new ImportMapping(['REF' => new ColumnTarget(CatalogField::Reference), 'PRICE' => new ColumnTarget(CatalogField::Price)], null, $rules);
    }

    private function validator(): RuleValidator
    {
        return new RuleValidator(new RuleSetFactory(new NumberParser()));
    }

    public function testAMappingWithoutRulesHasNothingToRefuse(): void
    {
        self::assertSame([], $this->validator()->validate($this->mapping([]), [['PRICE' => 'abc']]));
    }

    public function testRulesThatCanBeReadAndApplyToTheSampleAreAccepted(): void
    {
        $rules = [['type' => 'coefficient', 'column' => 'PRICE', 'factor' => '1.5']];

        self::assertSame([], $this->validator()->validate($this->mapping($rules), [['PRICE' => '10'], ['PRICE' => '20']]));
    }

    public function testARuleThatCannotBeReadIsRefusedWithItsPosition(): void
    {
        $issues = $this->validator()->validate($this->mapping([['type' => 'coefficient', 'column' => 'PRICE', 'factor' => '2'], ['type' => 'multiply', 'column' => 'PRICE']]));

        self::assertCount(1, $issues);
        self::assertSame(RuleValidator::REFUSED, $issues[0]->key);
        self::assertStringContainsString('Rule 2', $issues[0]->parameters['%reason']);
    }

    public function testARegularExpressionThatCannotBeCompiledIsRefused(): void
    {
        $issues = $this->validator()->validate($this->mapping([['type' => 'regex', 'column' => 'REF', 'pattern' => '/(unclosed/', 'replacement' => 'x']]));

        self::assertCount(1, $issues);
        self::assertSame(RuleValidator::REFUSED, $issues[0]->key);
    }

    public function testEachLineOfTheSampleTheRulesCannotComputeIsNamed(): void
    {
        $rules = [['type' => 'coefficient', 'column' => 'PRICE', 'factor' => '1.5']];

        $issues = $this->validator()->validate($this->mapping($rules), [['PRICE' => '10'], ['PRICE' => 'abc'], ['PRICE' => 'xyz']]);

        self::assertCount(2, $issues);
        self::assertSame(RuleValidator::FAILED_ON_SAMPLE, $issues[0]->key);
        self::assertStringContainsString('Sample line 2', $issues[0]->parameters['%reason']);
        self::assertStringContainsString('Sample line 3', $issues[1]->parameters['%reason']);
    }

    public function testTheSampleIsReadWithTheDecimalSeparatorOfTheProfile(): void
    {
        $rules = [['type' => 'coefficient', 'column' => 'PRICE', 'factor' => '1.5']];
        $sample = [['PRICE' => '1.234,50']];

        self::assertSame([], $this->validator()->validate($this->mapping($rules), $sample, ','));
        self::assertNotSame([], $this->validator()->validate($this->mapping($rules), $sample, '.'));
    }

    public function testTheColumnsTheRulesProduceAreTheOnesTheFileMayLack(): void
    {
        $rules = [['type' => 'fixed', 'column' => 'BRAND', 'value' => 'Acme']];

        self::assertSame(['BRAND'], $this->validator()->producedColumns($this->mapping($rules)));
        self::assertSame([], $this->validator()->producedColumns($this->mapping([['type' => 'nope', 'column' => 'BRAND']])));
    }
}
