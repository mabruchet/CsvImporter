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

namespace CsvImporter\Tests\Unit\Mapping;

use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\Grouping;
use CsvImporter\Mapping\ImportMapping;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportMappingV2Test extends TestCase
{
    private function example(): ImportMapping
    {
        return ImportMapping::fromJson((string) file_get_contents(\dirname(__DIR__, 3).'/Resources/example/profile-v2.json'));
    }

    public function testTheExampleProfileIsRead(): void
    {
        $mapping = $this->example();

        self::assertCount(16, $mapping->targets);
        self::assertSame('Tarif', $mapping->sheet);
        self::assertSame('MODELE', $mapping->headerFor(CatalogField::Title, 'fr_FR'));
        self::assertSame('MODEL_EN', $mapping->headerFor(CatalogField::Title, 'en_US'));
        self::assertNull($mapping->headerFor(CatalogField::Title));
        self::assertSame(['fr_FR', 'en_US'], $mapping->localesOf(CatalogField::Title));
        self::assertSame([null], $mapping->localesOf(CatalogField::Price));
        self::assertSame([], $mapping->localesOf(CatalogField::Template));
        self::assertEquals(new ColumnTarget(CatalogField::Attribute, 'Taille'), $mapping->targetOf('TAILLE'));
        self::assertEquals(new ColumnTarget(CatalogField::Feature, 'Couleur', 'fr_FR'), $mapping->targetOf('COULEUR'));
        self::assertCount(8, $mapping->rules);
        self::assertSame('filter', $mapping->rules[0]['type']);
        self::assertSame(['PIECES DETACHEES'], $mapping->rules[0]['notIn']);
        self::assertSame(['NR' => 'Noir', 'BL' => 'Blanc'], $mapping->rules[5]['values']);
        self::assertEquals(new Grouping('REF_PARENT'), $mapping->grouping);
        self::assertSame(0, $mapping->defaultCombination?->rankOf('M'));
        self::assertSame(1, $mapping->defaultCombination->rankOf('38'));
        self::assertSame(2, $mapping->defaultCombination->rankOf('42'));
        self::assertGreaterThan(2, $mapping->defaultCombination->rankOf('XL'));
    }

    public function testTheExampleProfileSurvivesARoundTrip(): void
    {
        $mapping = $this->example();

        self::assertEquals($mapping, ImportMapping::fromJson($mapping->toJson()));
        self::assertSame(2, json_decode($mapping->toJson(), true)['version']);
        self::assertSame(array_values($mapping->rules), json_decode($mapping->toJson(), true)['rules']);
    }

    public function testAProfileWithoutVersionIsAPlainMappingRewrittenAsVersionTwo(): void
    {
        $plain = '{"Réf":{"field":"reference"},"Désignation":{"field":"title"},"C:Couleur":{"field":"feature","name":"Couleur"}}';

        $mapping = ImportMapping::fromJson($plain);

        self::assertCount(3, $mapping->targets);
        self::assertEquals(new ColumnTarget(CatalogField::Feature, 'Couleur'), $mapping->targetOf('C:Couleur'));
        self::assertNull($mapping->sheet);
        self::assertSame([], $mapping->rules);
        self::assertNull($mapping->grouping);
        self::assertNull($mapping->defaultCombination);

        $rewritten = $mapping->toJson();

        self::assertSame(2, json_decode($rewritten, true)['version']);
        self::assertEquals($mapping, ImportMapping::fromJson($rewritten));
    }

    public function testAColumnNamedVersionIsNotTakenForTheEnvelope(): void
    {
        $mapping = ImportMapping::fromJson('{"version":{"field":"stock"},"Réf":{"field":"reference"}}');

        self::assertSame('version', $mapping->headerFor(CatalogField::Stock));
    }

    public function testAnEmptyVersionTwoProfileKeepsItsColumnsAnObject(): void
    {
        $json = (new ImportMapping([]))->toJson();

        self::assertStringContainsString('"columns":{}', $json);
        self::assertStringContainsString('"rules":[]', $json);
        self::assertEquals(new ImportMapping([]), ImportMapping::fromJson($json));
    }

    #[DataProvider('unknownVersions')]
    public function testAnUnknownVersionIsRefused(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('version');

        ImportMapping::fromJson($json);
    }

    public static function unknownVersions(): iterable
    {
        yield 'future' => ['{"version":3,"columns":{}}'];
        yield 'zero' => ['{"version":0,"columns":{}}'];
        yield 'text' => ['{"version":"2","columns":{}}'];
        yield 'null' => ['{"version":null,"columns":{}}'];
    }

    #[DataProvider('brokenEnvelopes')]
    public function testABrokenEnvelopeIsRefused(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ImportMapping::fromJson($json);
    }

    public static function brokenEnvelopes(): iterable
    {
        yield 'no columns' => ['{"version":2}'];
        yield 'rules not a list' => ['{"version":2,"columns":{},"rules":{"a":{}}}'];
        yield 'rule not an object' => ['{"version":2,"columns":{},"rules":["x"]}'];
        yield 'grouping with both' => ['{"version":2,"columns":{},"grouping":{"parentColumn":"A","keyColumns":["B"]}}'];
        yield 'grouping empty' => ['{"version":2,"columns":{},"grouping":{}}'];
        yield 'empty key columns' => ['{"version":2,"columns":{},"grouping":{"keyColumns":[],"prefix":"P-"}}'];
        yield 'default combination without attribute' => ['{"version":2,"columns":{},"defaultCombination":{"preferred":["M"]}}'];
        yield 'locale not a text' => ['{"version":2,"columns":{"A":{"field":"title","locale":3}}}'];
        yield 'sheet not a text' => ['{"version":2,"columns":{},"sheet":4}'];
    }

    public function testAnAbsentSheetAndAnEmptyOneBehaveAsDocumented(): void
    {
        self::assertNull(ImportMapping::fromJson('{"version":2,"columns":{}}')->sheet);
        self::assertNull(ImportMapping::fromJson('{"version":2,"sheet":null,"columns":{}}')->sheet);
    }

    public function testAGroupingByKeyColumnsSurvivesARoundTrip(): void
    {
        $mapping = new ImportMapping(['A' => new ColumnTarget(CatalogField::Reference)], null, [], new Grouping(null, ['Casque Jet', 'Noir'], 'P-'));

        self::assertEquals($mapping, ImportMapping::fromJson($mapping->toJson()));
    }
}
