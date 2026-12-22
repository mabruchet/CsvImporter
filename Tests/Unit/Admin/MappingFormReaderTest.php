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

namespace CsvImporter\Tests\Unit\Admin;

use CsvImporter\Admin\MappingFormReader;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\Grouping;
use CsvImporter\Mapping\ImportMapping;
use PHPUnit\Framework\TestCase;

final class MappingFormReaderTest extends TestCase
{
    private function example(): ImportMapping
    {
        return ImportMapping::fromJson((string) file_get_contents(\dirname(__DIR__, 3).'/Resources/example/profile-v2.json'));
    }

    /**
     * @return list<array{field: string, name: string}> the posted form of what the screen shows of a mapping
     */
    private function postedFrom(ImportMapping $mapping, array $headers): array
    {
        return array_map(static fn (string $header): array => [
            'field' => null === $mapping->targetOf($header) ? '' : $mapping->targetOf($header)->field->value,
            'name' => (string) $mapping->targetOf($header)?->name,
        ], $headers);
    }

    public function testAVersionTwoProfileSavedAgainByTheScreenLosesNothing(): void
    {
        $current = $this->example();
        $headers = array_values(array_filter($current->headers(), static fn (string $header): bool => 'REF_PARENT' !== $header));

        $read = (new MappingFormReader())->read($headers, $this->postedFrom($current, $headers), $current, ['REF_PARENT']);

        self::assertSame([], $read['errors']);
        self::assertEquals($current->rules, $read['mapping']->rules);
        self::assertEquals($current->grouping, $read['mapping']->grouping);
        self::assertEquals($current->defaultCombination, $read['mapping']->defaultCombination);
        self::assertSame('Tarif', $read['mapping']->sheet);
        self::assertEquals($current->targets, $read['mapping']->targets + $current->targets);
        self::assertEqualsCanonicalizing($current->headers(), $read['mapping']->headers());
        self::assertSame('en_US', $read['mapping']->targetOf('MODEL_EN')?->locale);
        self::assertSame('fr_FR', $read['mapping']->targetOf('MODELE')?->locale);
        self::assertSame('fr_FR', $read['mapping']->targetOf('COULEUR')?->locale);
        self::assertSame(CatalogField::Attribute, $read['mapping']->targetOf('TAILLE')?->field);
        self::assertSame('Taille', $read['mapping']->targetOf('TAILLE')->name);
        self::assertSame(CatalogField::ProductReference, $read['mapping']->targetOf('REF_PARENT')?->field);
    }

    public function testAColumnTheFileDoesNotHaveIsDroppedUnlessARuleProducesIt(): void
    {
        $current = new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'STOCK' => new ColumnTarget(CatalogField::Stock),
            'MARQUE' => new ColumnTarget(CatalogField::Brand),
        ]);

        $read = (new MappingFormReader())->read(['REF'], [['field' => 'reference']], $current, ['MARQUE']);

        self::assertSame([], $read['errors']);
        self::assertSame(['REF', 'MARQUE'], $read['mapping']->headers());
    }

    public function testAGroupingColumnTheFileDoesNotHaveIsReported(): void
    {
        $byParent = new ImportMapping([], null, [], new Grouping('PARENT'));
        $byKeys = new ImportMapping([], null, [], new Grouping(null, ['MODELE', 'COULEUR']));
        $reader = new MappingFormReader();

        self::assertSame([['%column' => 'PARENT']], array_column($reader->read(['REF'], [], $byParent)['errors'], 'parameters'));
        self::assertSame([['%column' => 'COULEUR']], array_column($reader->read(['MODELE'], [], $byKeys)['errors'], 'parameters'));
        self::assertSame([], $reader->read(['REF'], [], $byParent, ['PARENT'])['errors']);
        self::assertSame([], $reader->read(['REF', 'PARENT'], [], $byParent)['errors']);
    }

    public function testAColumnWhoseFieldChangesLosesItsLanguage(): void
    {
        $current = $this->example();

        $read = (new MappingFormReader())->read(['MODELE'], [['field' => 'price', 'name' => '']], $current);

        self::assertNull($read['mapping']->targetOf('MODELE')?->locale);
        self::assertSame(CatalogField::Price, $read['mapping']->targetOf('MODELE')->field);
    }

    public function testAColumnTheScreenIgnoresIsDropped(): void
    {
        $read = (new MappingFormReader())->read(['MODELE'], [['field' => '', 'name' => '']], $this->example());

        self::assertNull($read['mapping']->targetOf('MODELE'));
    }

    public function testACombinationColumnIgnoredOnTheScreenIsDropped(): void
    {
        $read = (new MappingFormReader())->read(['TAILLE'], [['field' => '', 'name' => 'Taille']], $this->example(), ['REF_PARENT']);

        self::assertNull($read['mapping']->targetOf('TAILLE'));
    }

    public function testWithoutACurrentMappingTheResultIsAPlainMapping(): void
    {
        $read = (new MappingFormReader())->read(['Réf', 'Prix'], [['field' => 'reference'], ['field' => 'price']]);

        self::assertSame(['Réf', 'Prix'], $read['mapping']->headers());
        self::assertSame([], $read['mapping']->rules);
        self::assertNull($read['mapping']->grouping);
        self::assertNull($read['mapping']->sheet);
    }

    public function testAnAttributeCannotBeChosenOnTheScreen(): void
    {
        $read = (new MappingFormReader())->read(['Taille'], [['field' => 'attribute', 'name' => 'Taille']]);

        self::assertCount(1, $read['errors']);
        self::assertNull($read['mapping']->targetOf('Taille'));
    }

    public function testTheScreenOffersTheNewFieldsButNotTheAttribute(): void
    {
        $offered = MappingFormReader::offeredFields();

        self::assertContains(CatalogField::ProductReference, $offered);
        self::assertContains(CatalogField::MetaTitle, $offered);
        self::assertNotContains(CatalogField::Attribute, $offered);
    }
}
