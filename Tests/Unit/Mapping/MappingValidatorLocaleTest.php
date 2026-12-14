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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MappingValidatorLocaleTest extends TestCase
{
    /**
     * @param array<string, ColumnTarget> $targets
     *
     * @return list<string>
     */
    private function keysOfIssues(array $targets): array
    {
        $issues = (new MappingValidator())->validate(new ImportMapping(['Réf' => new ColumnTarget(CatalogField::Reference)] + $targets), ImportMode::CreateOrUpdate);

        return array_map(static fn ($issue) => $issue->key, $issues);
    }

    public function testTheSameFieldTwiceInTheSameLanguageIsRefused(): void
    {
        self::assertSame(
            ['The field "%field" is mapped to several columns'],
            $this->keysOfIssues(['A' => new ColumnTarget(CatalogField::Title, null, 'fr_FR'), 'B' => new ColumnTarget(CatalogField::Title, null, 'fr_FR')]),
        );
    }

    public function testTheSameFieldInTwoLanguagesIsAccepted(): void
    {
        self::assertSame([], $this->keysOfIssues(['A' => new ColumnTarget(CatalogField::Title, null, 'fr_FR'), 'B' => new ColumnTarget(CatalogField::Title, null, 'en_US')]));
    }

    public function testAFieldWithAndWithoutLanguageAreTwoMappings(): void
    {
        self::assertSame([], $this->keysOfIssues(['A' => new ColumnTarget(CatalogField::Title), 'B' => new ColumnTarget(CatalogField::Title, null, 'en_US')]));
        self::assertCount(1, $this->keysOfIssues(['A' => new ColumnTarget(CatalogField::Title), 'B' => new ColumnTarget(CatalogField::Title)]));
    }

    public function testALanguageOnAFieldThatHasNoneIsRefused(): void
    {
        self::assertSame(
            ['The column "%column" cannot be given a language'],
            $this->keysOfIssues(['Prix' => new ColumnTarget(CatalogField::Price, null, 'fr_FR')]),
        );
    }

    #[DataProvider('badLocales')]
    public function testALanguageMustLookLikeFrFr(string $locale): void
    {
        self::assertSame(
            ['The language of the column "%column" must look like "fr_FR"'],
            $this->keysOfIssues(['A' => new ColumnTarget(CatalogField::Title, null, $locale)]),
        );
    }

    public static function badLocales(): iterable
    {
        yield ['fr'];
        yield ['fr-FR'];
        yield ['FR_fr'];
        yield ['fr_FR '];
        yield [''];
    }

    public function testEveryLocalizedFieldTakesALanguage(): void
    {
        foreach ([CatalogField::Title, CatalogField::Chapo, CatalogField::Description, CatalogField::MetaTitle, CatalogField::MetaDescription, CatalogField::MetaKeywords] as $field) {
            self::assertSame([], $this->keysOfIssues(['A' => new ColumnTarget($field, null, 'en_US')]), $field->value);
        }

        self::assertSame([], $this->keysOfIssues([
            'F' => new ColumnTarget(CatalogField::Feature, 'Couleur', 'en_US'),
            'T' => new ColumnTarget(CatalogField::Attribute, 'Taille', 'en_US'),
        ]));
    }

    public function testNoOtherFieldTakesALanguage(): void
    {
        $localized = [CatalogField::Title, CatalogField::Chapo, CatalogField::Description, CatalogField::MetaTitle, CatalogField::MetaDescription, CatalogField::MetaKeywords, CatalogField::Feature, CatalogField::Attribute];

        foreach (CatalogField::cases() as $field) {
            if (\in_array($field, $localized, true)) {
                continue;
            }

            self::assertSame(['The column "%column" cannot be given a language'], $this->keysOfIssues(['A' => new ColumnTarget($field, null, 'fr_FR')]), $field->value);
        }
    }

    public function testAnAttributeNeedsItsName(): void
    {
        self::assertSame(['The column "%column" needs the name of its attribute'], $this->keysOfIssues(['T' => new ColumnTarget(CatalogField::Attribute)]));
        self::assertSame(['The column "%column" needs the name of its attribute'], $this->keysOfIssues(['T' => new ColumnTarget(CatalogField::Attribute, '  ')]));
        self::assertSame([], $this->keysOfIssues(['T' => new ColumnTarget(CatalogField::Attribute, 'Taille')]));
    }
}
