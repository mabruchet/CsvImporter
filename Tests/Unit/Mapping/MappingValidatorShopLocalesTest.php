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

use CsvImporter\Import\ImportMode;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Mapping\ShopLocales;
use PHPUnit\Framework\TestCase;

final class MappingValidatorShopLocalesTest extends TestCase
{
    /**
     * @param array<string, ColumnTarget> $targets
     *
     * @return list<array{string, array<string, string>}>
     */
    private function issues(array $targets): array
    {
        $shop = new ShopLocales(static fn (): array => ['default' => 'fr_FR', 'active' => ['fr_FR', 'en_US']]);
        $issues = (new MappingValidator($shop))->validate(new ImportMapping(['Réf' => new ColumnTarget(CatalogField::Reference)] + $targets), ImportMode::CreateOrUpdate);

        return array_map(static fn ($issue): array => [$issue->key, $issue->parameters], $issues);
    }

    public function testATitleWithoutLanguageAndATitleInTheDefaultLanguageAreTheSameLanguage(): void
    {
        self::assertSame(
            [['The field "%field" is mapped to several columns', ['%field' => 'title (fr_FR)']]],
            $this->issues(['A' => new ColumnTarget(CatalogField::Title), 'B' => new ColumnTarget(CatalogField::Title, null, 'fr_FR')]),
        );
        self::assertSame(
            [['The field "%field" is mapped to several columns', ['%field' => 'title (fr_FR)']]],
            $this->issues(['A' => new ColumnTarget(CatalogField::Title, null, 'fr_FR'), 'B' => new ColumnTarget(CatalogField::Title)]),
        );
    }

    public function testATitleWithoutLanguageAndATitleInAnotherLanguageStayTwoMappings(): void
    {
        self::assertSame([], $this->issues(['A' => new ColumnTarget(CatalogField::Title), 'B' => new ColumnTarget(CatalogField::Title, null, 'en_US')]));
    }

    public function testAFieldThatHasNoLanguageIsStillReportedByItsOwnName(): void
    {
        self::assertSame(
            [['The field "%field" is mapped to several columns', ['%field' => 'price']]],
            $this->issues(['A' => new ColumnTarget(CatalogField::Price), 'B' => new ColumnTarget(CatalogField::Price)]),
        );
    }

    public function testALanguageThatTheShopDoesNotHaveIsRefused(): void
    {
        self::assertSame(
            [['The language "%locale" of the column "%column" is not a language of the shop', ['%locale' => 'de_DE', '%column' => 'Titel']]],
            $this->issues(['Titel' => new ColumnTarget(CatalogField::Title, null, 'de_DE')]),
        );
        self::assertSame(
            [['The language "%locale" of the column "%column" is not a language of the shop', ['%locale' => 'de_DE', '%column' => 'Farbe']]],
            $this->issues(['Farbe' => new ColumnTarget(CatalogField::Feature, 'Couleur', 'de_DE')]),
        );
    }

    public function testWithoutTheLanguagesOfTheShopOnlyTheShapeOfTheLanguageIsChecked(): void
    {
        $issues = (new MappingValidator())->validate(new ImportMapping(['Réf' => new ColumnTarget(CatalogField::Reference), 'Titel' => new ColumnTarget(CatalogField::Title, null, 'de_DE')]), ImportMode::CreateOrUpdate);

        self::assertSame([], $issues);
    }
}
