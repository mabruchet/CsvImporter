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

use CsvImporter\Parsing\NumberParser;
use CsvImporter\Rule\RuleDefinitionException;
use CsvImporter\Rule\RuleSet;
use CsvImporter\Rule\RuleSetFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuleSetTest extends TestCase
{
    private const PROFILE_ROW = ['REF' => 'CA-100-L', 'MODELE' => 'CASQUE JET ABS', 'PRIX_ACHAT' => '42,00', 'POIDS_G' => '1250', 'COULEUR' => 'NR', 'FAMILLE' => 'CASQUES JET', 'MARQUE' => ''];

    /**
     * @param array<string, mixed>  $rule
     * @param array<string, string> $cells
     */
    #[DataProvider('transformations')]
    public function testEachRuleRewritesTheCell(array $rule, array $cells, ?string $separator, string $column, string $expected): void
    {
        $outcome = self::set([$rule])->apply($cells, $separator);

        self::assertNull($outcome->failure);
        self::assertNotNull($outcome->cells);
        self::assertSame($expected, $outcome->cells[$column]);
    }

    public static function transformations(): iterable
    {
        $coefficient = ['type' => 'coefficient', 'column' => 'P', 'factor' => '1.8', 'ending' => '0.90'];
        $price = static fn (string $value): array => ['P' => $value];

        yield 'ending 40' => [$coefficient, $price('40,00'), ',', 'P', '72,90'];
        yield 'ending 42' => [$coefficient, $price('42,00'), ',', 'P', '75,90'];
        yield 'ending 45' => [$coefficient, $price('45,00'), ',', 'P', '81,90'];
        yield 'ending dot separator' => [$coefficient, $price('40.00'), '.', 'P', '72.90'];
        yield 'ending without separator' => [$coefficient, $price('40.00'), null, 'P', '72.90'];
        yield 'ending above the ending of the same unit' => [['type' => 'coefficient', 'column' => 'P', 'factor' => 1, 'ending' => '0.90'], $price('72,95'), ',', 'P', '73,90'];
        yield 'ending already reached' => [['type' => 'coefficient', 'column' => 'P', 'factor' => '1', 'ending' => '0.90'], $price('72,90'), ',', 'P', '72,90'];
        yield 'factor given as a float' => [['type' => 'coefficient', 'column' => 'P', 'factor' => 1.8, 'ending' => '0.90'], $price('42,00'), ',', 'P', '75,90'];
        yield 'rounding half up' => [['type' => 'coefficient', 'column' => 'P', 'factor' => '1.5'], $price('1,01'), ',', 'P', '1,52'];
        yield 'decimals' => [['type' => 'coefficient', 'column' => 'P', 'factor' => '2', 'decimals' => 0], $price('1,25'), ',', 'P', '3'];
        yield 'target column' => [['type' => 'coefficient', 'column' => 'P', 'target' => 'Q', 'factor' => '2'], $price('10'), ',', 'Q', '20,00'];
        yield 'thousands in the source' => [['type' => 'coefficient', 'column' => 'P', 'factor' => '1.1'], $price('1 000,00'), ',', 'P', '1100,00'];
        yield 'grams to kilograms' => [['type' => 'unit', 'column' => 'W', 'from' => 'g', 'to' => 'kg'], ['W' => '500'], ',', 'W', '0,5'];
        yield 'grams to kilograms, never cut' => [['type' => 'unit', 'column' => 'W', 'from' => 'g', 'to' => 'kg'], ['W' => '1250'], ',', 'W', '1,25'];
        yield 'one gram keeps its three decimals' => [['type' => 'unit', 'column' => 'W', 'from' => 'g', 'to' => 'kg'], ['W' => '1'], '.', 'W', '0.001'];
        yield 'milligrams to kilograms' => [['type' => 'unit', 'column' => 'W', 'from' => 'mg', 'to' => 'kg'], ['W' => '1'], '.', 'W', '0.000001'];
        yield 'metres to millimetres' => [['type' => 'unit', 'column' => 'W', 'from' => 'm', 'to' => 'mm'], ['W' => '1,5'], ',', 'W', '1500'];
        yield 'centilitres to litres' => [['type' => 'unit', 'column' => 'W', 'from' => 'cl', 'to' => 'l'], ['W' => '75'], ',', 'W', '0,75'];
        yield 'same unit' => [['type' => 'unit', 'column' => 'W', 'from' => 'kg', 'to' => 'kg'], ['W' => '2,50'], ',', 'W', '2,5'];
        yield 'regex with a suffix' => [['type' => 'regex', 'column' => 'REF', 'target' => 'REF_PARENT', 'pattern' => '/^(.+)-[A-Z0-9]{1,3}$/', 'replacement' => '$1'], ['REF' => 'CA-100-S'], null, 'REF_PARENT', 'CA-100'];
        yield 'regex without a suffix' => [['type' => 'regex', 'column' => 'REF', 'target' => 'REF_PARENT', 'pattern' => '/^(.+)-[A-Z0-9]{1,3}$/', 'replacement' => '$1'], ['REF' => '06015162'], null, 'REF_PARENT', '06015162'];
        yield 'regex in place' => [['type' => 'regex', 'column' => 'REF', 'pattern' => '#\s+#', 'replacement' => ''], ['REF' => 'A B  C'], null, 'REF', 'ABC'];
        yield 'case with a kept word' => [['type' => 'case', 'column' => 'M', 'keep' => ['ABS']], ['M' => 'CASQUE JET ABS NOIR'], null, 'M', 'Casque jet ABS noir'];
        yield 'case, kept word compared without case' => [['type' => 'case', 'column' => 'M', 'keep' => ['ABS']], ['M' => 'casque abs'], null, 'M', 'Casque ABS'];
        yield 'case, kept word first' => [['type' => 'case', 'column' => 'M', 'keep' => ['LED']], ['M' => 'led PHARE'], null, 'M', 'LED phare'];
        yield 'case, hyphen and accents' => [['type' => 'case', 'column' => 'M', 'keep' => []], ['M' => 'ÉCLAIRAGE LED-ARRIÈRE'], null, 'M', 'Éclairage led-arrière'];
        yield 'map' => [['type' => 'map', 'column' => 'C', 'values' => ['NR' => 'Noir', 'BL' => 'Blanc']], ['C' => 'NR'], null, 'C', 'Noir'];
        yield 'map, value not listed' => [['type' => 'map', 'column' => 'C', 'values' => ['NR' => 'Noir']], ['C' => 'RG'], null, 'C', 'RG'];
        yield 'map, other case' => [['type' => 'map', 'column' => 'C', 'values' => ['NR' => 'Noir']], ['C' => ' nr '], null, 'C', 'Noir'];
        yield 'map, numeric keys' => [['type' => 'map', 'column' => 'C', 'values' => ['1' => 'One']], ['C' => '1'], null, 'C', 'One'];
        yield 'fixed over a value' => [['type' => 'fixed', 'column' => 'B', 'value' => 'Acme'], ['B' => 'Other'], null, 'B', 'Acme'];
        yield 'fixed creates the column' => [['type' => 'fixed', 'column' => 'B', 'value' => 'Acme'], ['X' => '1'], null, 'B', 'Acme'];
    }

    #[DataProvider('emptyCells')]
    public function testAnEmptyOrMissingNumberIsLeftAlone(string $type): void
    {
        $rule = 'coefficient' === $type ? ['type' => 'coefficient', 'column' => 'P', 'factor' => '2'] : ['type' => 'unit', 'column' => 'P', 'from' => 'g', 'to' => 'kg'];

        foreach ([['P' => ''], ['P' => '  '], ['Q' => '1']] as $cells) {
            $outcome = self::set([$rule])->apply($cells, ',');

            self::assertNull($outcome->failure);
            self::assertSame($cells, $outcome->cells);
        }
    }

    public static function emptyCells(): iterable
    {
        yield ['coefficient'];
        yield ['unit'];
    }

    public function testAnUnreadableNumberFailsTheLine(): void
    {
        $outcome = self::set([['type' => 'coefficient', 'column' => 'P', 'factor' => '2']])->apply(['P' => 'abc'], ',');

        self::assertNull($outcome->cells);
        self::assertNull($outcome->skipReason);
        self::assertSame('The value "%value" of the column "%column" is not a number', $outcome->failure?->key);
        self::assertSame(['%value' => 'abc', '%column' => 'P'], $outcome->failure->parameters);
    }

    public function testANegativeNumberCannotTakeAnEnding(): void
    {
        $outcome = self::set([['type' => 'coefficient', 'column' => 'P', 'factor' => '2', 'ending' => '0.90']])->apply(['P' => '-5'], '.');

        self::assertSame('The column "%column" cannot hold a negative number', $outcome->failure?->key);
    }

    public function testAFilterSkipsTheLineWithItsReason(): void
    {
        $set = self::set([['type' => 'filter', 'column' => 'F', 'notIn' => ['PIECES DETACHEES'], 'reason' => 'Family not sold']]);

        $skipped = $set->apply(['F' => ' pieces detachees '], null);

        self::assertNull($skipped->cells);
        self::assertNull($skipped->failure);
        self::assertSame('The line was left out by a filter: %reason', $skipped->skipReason?->key);
        self::assertSame(['%reason' => 'Family not sold'], $skipped->skipReason->parameters);
        self::assertSame(['F' => 'CASQUES JET'], $set->apply(['F' => 'CASQUES JET'], null)->cells);
    }

    public function testAFilterKeepsOnlyTheListedValuesWithIn(): void
    {
        $set = self::set([['type' => 'filter', 'column' => 'F', 'in' => ['Helmets'], 'reason' => 'Only helmets']]);

        self::assertNotNull($set->apply(['F' => 'HELMETS'], null)->cells);
        self::assertNotNull($set->apply(['F' => 'Boots'], null)->skipReason);
        self::assertNotNull($set->apply([], null)->skipReason);
    }

    public function testEachRuleSeesTheOutputOfThePreviousOne(): void
    {
        $set = self::set([
            ['type' => 'map', 'column' => 'C', 'values' => ['NR' => 'noir']],
            ['type' => 'case', 'column' => 'C'],
            ['type' => 'regex', 'column' => 'C', 'target' => 'D', 'pattern' => '/^N/', 'replacement' => 'n'],
        ]);

        self::assertSame(['C' => 'Noir', 'D' => 'noir'], $set->apply(['C' => 'NR'], null)->cells);
    }

    public function testASkipStopsTheChain(): void
    {
        $set = self::set([
            ['type' => 'filter', 'column' => 'F', 'in' => ['a'], 'reason' => 'x'],
            ['type' => 'coefficient', 'column' => 'P', 'factor' => '2'],
        ]);

        self::assertNotNull($set->apply(['F' => 'b', 'P' => 'abc'], null)->skipReason);
    }

    public function testTheRulesOfTheExampleProfileBuildAndRewriteALine(): void
    {
        $profile = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/Resources/example/profile-v2.json'), true, 512, \JSON_THROW_ON_ERROR);
        $set = self::set($profile['rules']);

        $outcome = $set->apply(self::PROFILE_ROW, ',');

        self::assertNull($outcome->failure);
        self::assertNull($outcome->skipReason);
        self::assertSame('CA-100', $outcome->cells['REF_PARENT'] ?? null);
        self::assertSame('Casque jet ABS', $outcome->cells['MODELE']);
        self::assertSame('75,90', $outcome->cells['PRIX_ACHAT']);
        self::assertSame('1,25', $outcome->cells['POIDS_G']);
        self::assertSame('Noir', $outcome->cells['COULEUR']);
        self::assertSame('Casques > Jet', $outcome->cells['FAMILLE']);
        self::assertSame('Acme', $outcome->cells['MARQUE']);
        self::assertSame('CA-100-L', $outcome->cells['REF']);
        self::assertSame(['REF_PARENT', 'MARQUE'], $set->producedColumns());
    }

    public function testAColumnTheRulesCreateIsProduced(): void
    {
        $set = self::set([
            ['type' => 'fixed', 'column' => 'BRAND', 'value' => 'Acme'],
            ['type' => 'regex', 'column' => 'REF', 'target' => 'PARENT', 'pattern' => '/-.+$/', 'replacement' => ''],
            ['type' => 'case', 'column' => 'PARENT'],
            ['type' => 'coefficient', 'column' => 'PRICE', 'target' => 'RETAIL', 'factor' => '2'],
            ['type' => 'map', 'column' => 'COLOR', 'target' => 'COLOUR', 'values' => ['a' => 'b']],
            ['type' => 'fixed', 'column' => 'REF', 'value' => 'x'],
        ]);

        self::assertSame(['BRAND', 'PARENT', 'RETAIL', 'COLOUR'], $set->producedColumns());
    }

    public function testASetWithoutRulesChangesNothing(): void
    {
        $set = self::set([]);

        self::assertSame(['A' => '1'], $set->apply(['A' => '1'], null)->cells);
        self::assertSame([], $set->producedColumns());
        self::assertSame([], $set->trySample([['A' => '1']], null));
    }

    public function testTheSampleReportsTheLinesThatFail(): void
    {
        $set = self::set([['type' => 'coefficient', 'column' => 'P', 'factor' => '2'], ['type' => 'filter', 'column' => 'F', 'notIn' => ['x'], 'reason' => 'r']]);

        $problems = $set->trySample([['P' => '1'], ['P' => 'abc'], ['P' => '2', 'F' => 'x'], ['P' => '1,2,3,4']], ',');

        self::assertSame([
            'Sample line 2: The value "abc" of the column "P" is not a number',
            'Sample line 4: The value "1,2,3,4" of the column "P" is not a number',
        ], $problems);
    }

    /**
     * @param array<string, mixed> $rule
     */
    #[DataProvider('invalidDefinitions')]
    public function testAnInvalidDefinitionIsRefusedWithItsIndex(array $rule, string $problem): void
    {
        try {
            self::factory()->fromArray([['type' => 'fixed', 'column' => 'A', 'value' => '1'], $rule]);
            self::fail('The definition should be refused');
        } catch (RuleDefinitionException $exception) {
            self::assertSame(1, $exception->ruleIndex);
            self::assertStringStartsWith('Rule 2: ', $exception->getMessage());
            self::assertStringContainsString($problem, $exception->getMessage());
        }
    }

    public static function invalidDefinitions(): iterable
    {
        yield 'unknown type' => [['type' => 'shout', 'column' => 'A'], 'unknown'];
        yield 'no type' => [['column' => 'A'], 'unknown'];
        yield 'no column' => [['type' => 'fixed', 'value' => '1'], 'column is missing'];
        yield 'misspelt key' => [['type' => 'coefficient', 'column' => 'A', 'factor' => '2', 'endin' => '0.9'], 'does not take: endin'];
        yield 'regex too long' => [['type' => 'regex', 'column' => 'A', 'pattern' => '/'.str_repeat('a', 200).'/', 'replacement' => ''], 'longer than 200'];
        yield 'regex e modifier' => [['type' => 'regex', 'column' => 'A', 'pattern' => '/x/e', 'replacement' => ''], 'modifier e'];
        yield 'regex without delimiter' => [['type' => 'regex', 'column' => 'A', 'pattern' => 'x', 'replacement' => ''], 'delimiter'];
        yield 'regex not closed' => [['type' => 'regex', 'column' => 'A', 'pattern' => '/x', 'replacement' => ''], 'closing delimiter'];
        yield 'regex not compilable' => [['type' => 'regex', 'column' => 'A', 'pattern' => '/(x/', 'replacement' => ''], 'does not compile'];
        yield 'regex unknown modifier' => [['type' => 'regex', 'column' => 'A', 'pattern' => '/x/Q', 'replacement' => ''], 'does not compile'];
        yield 'unit across families' => [['type' => 'unit', 'column' => 'A', 'from' => 'g', 'to' => 'cm'], 'do not convert'];
        yield 'unit unknown' => [['type' => 'unit', 'column' => 'A', 'from' => 'lb', 'to' => 'kg'], 'do not convert'];
        yield 'factor not numeric' => [['type' => 'coefficient', 'column' => 'A', 'factor' => 'abc'], 'factor must be'];
        yield 'factor zero' => [['type' => 'coefficient', 'column' => 'A', 'factor' => '0'], 'above zero'];
        yield 'factor missing' => [['type' => 'coefficient', 'column' => 'A'], 'factor is missing'];
        yield 'ending above one' => [['type' => 'coefficient', 'column' => 'A', 'factor' => '1', 'ending' => '1.90'], 'below one'];
        yield 'decimals not a number' => [['type' => 'coefficient', 'column' => 'A', 'factor' => '1', 'decimals' => 'x'], 'decimals'];
        yield 'map empty' => [['type' => 'map', 'column' => 'A', 'values' => []], 'values'];
        yield 'filter both' => [['type' => 'filter', 'column' => 'A', 'in' => ['a'], 'notIn' => ['b'], 'reason' => 'r'], 'either in or notIn'];
        yield 'filter neither' => [['type' => 'filter', 'column' => 'A', 'reason' => 'r'], 'either in or notIn'];
        yield 'filter without reason' => [['type' => 'filter', 'column' => 'A', 'in' => ['a']], 'reason is missing'];
        yield 'filter with a target' => [['type' => 'filter', 'column' => 'A', 'target' => 'B', 'in' => ['a'], 'reason' => 'r'], 'no target'];
        yield 'case keep not a list' => [['type' => 'case', 'column' => 'A', 'keep' => 'ABS'], 'list of texts'];
    }

    public function testACatastrophicPatternFailsTheLineWithoutWarning(): void
    {
        $set = self::set([['type' => 'regex', 'column' => 'A', 'pattern' => '/^(a+)+$/', 'replacement' => 'x']]);
        $backtrackLimit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        $warnings = [];

        ini_set('pcre.backtrack_limit', '100');
        ini_set('pcre.jit', '0');
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $outcome = $set->apply(['A' => str_repeat('a', 40).'b'], null);
        } finally {
            restore_error_handler();
            ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
            ini_set('pcre.jit', (string) $jit);
        }

        self::assertSame([], $warnings);
        self::assertNull($outcome->cells);
        self::assertSame('The regular expression could not be applied to the column "%column": %error', $outcome->failure?->key);
        self::assertSame('A', $outcome->failure->parameters['%column']);
        self::assertSame('Backtrack limit exhausted', $outcome->failure->parameters['%error']);
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private static function set(array $rules): RuleSet
    {
        return self::factory()->fromArray($rules);
    }

    private static function factory(): RuleSetFactory
    {
        return new RuleSetFactory(new NumberParser());
    }
}
