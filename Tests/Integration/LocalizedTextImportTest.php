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

namespace CsvImporter\Tests\Integration;

use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\ImportMapping;
use Thelia\Model\FeatureProductQuery;
use Thelia\Model\Map\ProductI18nTableMap;
use Thelia\Model\ProductI18nQuery;
use Thelia\Test\IntegrationTestCase;

final class LocalizedTextImportTest extends IntegrationTestCase
{
    use ImportTestSupport;

    private const OTHER = 'fr_FR';
    private const HEADER = ['REF', 'TITLE', 'TITLE_FR', 'SHORT_FR', 'LONG_FR', 'META_TITLE', 'META_TITLE_FR', 'META_DESCRIPTION_FR', 'PRICE', 'FAMILY'];

    private function row(array $overrides = []): array
    {
        return array_replace(['LT-1', 'Jet helmet', 'Casque jet', 'Accroche française', '<p>Description française</p>', 'Jet helmet meta', 'Méta casque', 'Description méta française', '10', 'Helmets'], $overrides);
    }

    private function mapping(bool $explicitDefaultLocale = false): ImportMapping
    {
        return new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'TITLE' => new ColumnTarget(CatalogField::Title, null, $explicitDefaultLocale ? $this->locale() : null),
            'TITLE_FR' => new ColumnTarget(CatalogField::Title, null, self::OTHER),
            'SHORT_FR' => new ColumnTarget(CatalogField::Chapo, null, self::OTHER),
            'LONG_FR' => new ColumnTarget(CatalogField::Description, null, self::OTHER),
            'META_TITLE' => new ColumnTarget(CatalogField::MetaTitle, null, $this->locale()),
            'META_TITLE_FR' => new ColumnTarget(CatalogField::MetaTitle, null, self::OTHER),
            'META_DESCRIPTION_FR' => new ColumnTarget(CatalogField::MetaDescription, null, self::OTHER),
            'PRICE' => new ColumnTarget(CatalogField::Price),
            'FAMILY' => new ColumnTarget(CatalogField::Category),
        ]);
    }

    private function stored(string $locale, string $reference = 'LT-1'): ProductI18nQuery
    {
        return ProductI18nQuery::create()->filterById($this->product($reference)->getId())->filterByLocale($locale);
    }

    public function testItWritesTheTextsOfEveryLanguageOfAProductItCreates(): void
    {
        $job = $this->importCsv($this->csv([self::HEADER, $this->row()]), mapping: $this->mapping());

        self::assertSame(1, $job->getCreatedRows());
        $english = $this->stored($this->locale())->findOne();
        $french = $this->stored(self::OTHER)->findOne();

        self::assertSame('Jet helmet', $english->getTitle());
        self::assertSame('Jet helmet meta', $english->getMetaTitle());
        self::assertNull($english->getMetaDescription());
        self::assertSame('Casque jet', $french->getTitle());
        self::assertSame('Accroche française', $french->getChapo());
        self::assertSame('Description française', trim(strip_tags((string) $french->getDescription())));
        self::assertSame('Méta casque', $french->getMetaTitle());
        self::assertSame('Description méta française', $french->getMetaDescription());
    }

    public function testAColumnNamingTheDefaultLanguageReadsLikeAColumnNamingNoLanguage(): void
    {
        $this->importCsv($this->csv([self::HEADER, $this->row()]), mapping: $this->mapping(explicitDefaultLocale: true));

        self::assertSame('Jet helmet', $this->stored($this->locale())->findOne()->getTitle());
        self::assertSame('Casque jet', $this->stored(self::OTHER)->findOne()->getTitle());
    }

    public function testAnEmptyCellOfALanguageNeverErasesWhatTheProductHoldsInIt(): void
    {
        $this->importCsv($this->csv([self::HEADER, $this->row()]), mapping: $this->mapping());
        $url = $this->product('LT-1')->getRewrittenUrl($this->locale());

        $job = $this->importCsv($this->csv([self::HEADER, $this->row([2 => '', 3 => '', 4 => '', 6 => '', 7 => '', 5 => 'Jet helmet meta changed'])]), mapping: $this->mapping());

        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame('Jet helmet meta changed', $this->stored($this->locale())->findOne()->getMetaTitle());

        $french = $this->stored(self::OTHER)->findOne();
        self::assertSame('Casque jet', $french->getTitle());
        self::assertSame('Accroche française', $french->getChapo());
        self::assertNotSame('', trim((string) $french->getDescription()));
        self::assertSame('Méta casque', $french->getMetaTitle());
        self::assertSame('Description méta française', $french->getMetaDescription());
        self::assertSame($url, $this->product('LT-1')->getRewrittenUrl($this->locale()));
    }

    public function testOnlyTheLanguageThatChangedIsWrittenAndTheOthersCountAsUnchanged(): void
    {
        $this->importCsv($this->csv([self::HEADER, $this->row()]), mapping: $this->mapping());

        $job = $this->importCsv($this->csv([self::HEADER, $this->row()]), mapping: $this->mapping());
        self::assertSame(1, $job->getUnchangedRows());

        $job = $this->importCsv($this->csv([self::HEADER, $this->row([2 => 'Casque jet intégral'])]), mapping: $this->mapping());
        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame('Casque jet intégral', $this->stored(self::OTHER)->findOne()->getTitle());
        self::assertSame('Jet helmet', $this->stored($this->locale())->findOne()->getTitle());
    }

    public function testTheTextsOfALanguageThatTheRowLeavesEmptyAreKeptWhenAnotherOfItChanges(): void
    {
        $this->importCsv($this->csv([self::HEADER, $this->row()]), mapping: $this->mapping());

        $job = $this->importCsv($this->csv([self::HEADER, $this->row([2 => 'Casque jet intégral', 3 => '', 4 => ''])]), mapping: $this->mapping());

        self::assertSame(1, $job->getUpdatedRows());
        $french = $this->stored(self::OTHER)->findOne();
        self::assertSame('Casque jet intégral', $french->getTitle());
        self::assertSame('Accroche française', $french->getChapo());
        self::assertSame('Description française', trim(strip_tags((string) $french->getDescription())));
    }

    public function testAFeatureIsReadFromTheColumnOfTheDefaultLanguageAndTheOtherOnesAreReportedAsNotRead(): void
    {
        $mapping = $this->mapping();
        $mapping = new ImportMapping([...$mapping->targets, 'COLOR' => new ColumnTarget(CatalogField::Feature, 'Color', $this->locale()), 'COULEUR' => new ColumnTarget(CatalogField::Feature, 'Color', self::OTHER)], null, [], null, null);

        $job = $this->importCsv($this->csv([[...self::HEADER, 'COLOR', 'COULEUR'], [...$this->row(), 'Red', 'Rouge']]), mapping: $mapping);

        self::assertSame(1, $job->getCreatedRows());
        self::assertSame(1, FeatureProductQuery::create()->filterByProductId($this->product('LT-1')->getId())->count());

        $warnings = $this->reportLines($job, 'warning');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('COULEUR', $warnings[0]->getMessage());
    }

    public function testAProductToCreateNeedsATitleInAtLeastOneLanguage(): void
    {
        $job = $this->importCsv($this->csv([self::HEADER, $this->row([1 => '', 2 => ''])]), mapping: $this->mapping());

        self::assertSame(1, $job->getFailedRows());
        self::assertNull($this->product('LT-1'));
        self::assertStringContainsString('title', $this->reportLines($job, 'failed')[0]->getMessage());
    }

    private function mappingWithoutTheDefaultLanguageTitle(): ImportMapping
    {
        return new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'TITLE_FR' => new ColumnTarget(CatalogField::Title, null, self::OTHER),
            'LONG_FR' => new ColumnTarget(CatalogField::Description, null, self::OTHER),
            'PRICE' => new ColumnTarget(CatalogField::Price),
            'FAMILY' => new ColumnTarget(CatalogField::Category),
        ]);
    }

    private function frenchOnly(array $overrides = []): array
    {
        return [['REF', 'TITLE_FR', 'LONG_FR', 'PRICE', 'FAMILY'], array_replace(['LT-1', 'Casque jet', '<p>Description française</p>', '10', 'Helmets'], $overrides)];
    }

    public function testAProductIsCreatedFromATitleThatIsOnlyGivenInAnotherLanguageThanTheDefaultOne(): void
    {
        $job = $this->importCsv($this->csv($this->frenchOnly()), mapping: $this->mappingWithoutTheDefaultLanguageTitle());

        self::assertSame(1, $job->getCreatedRows());
        self::assertSame(0, $job->getFailedRows());
        self::assertSame('Casque jet', $this->stored(self::OTHER)->findOne()->getTitle());
        self::assertNull($this->stored($this->locale())->findOne(), 'the product is created in the language of its title, not in the default one');
        self::assertSame('Description française', trim(strip_tags((string) $this->stored(self::OTHER)->findOne()->getDescription())));

        $job = $this->importCsv($this->csv($this->frenchOnly()), mapping: $this->mappingWithoutTheDefaultLanguageTitle());

        self::assertSame(1, $job->getUnchangedRows());
        self::assertSame(0, $job->getFailedRows());
    }

    public function testATextWithoutALanguageNeverMakesATitleLessRowInTheDefaultLanguage(): void
    {
        $mapping = new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'TITLE_FR' => new ColumnTarget(CatalogField::Title, null, self::OTHER),
            'SHORT' => new ColumnTarget(CatalogField::Chapo),
            'PRICE' => new ColumnTarget(CatalogField::Price),
            'FAMILY' => new ColumnTarget(CatalogField::Category),
        ]);
        $csv = $this->csv([['REF', 'TITLE_FR', 'SHORT', 'PRICE', 'FAMILY'], ['LT-1', 'Casque jet', '<p>Chapô</p>', '10', 'Helmets']]);

        $job = $this->importCsv($csv, mapping: $mapping);

        self::assertSame(1, $job->getCreatedRows());
        self::assertSame(0, $job->getFailedRows());
        self::assertSame('Casque jet', $this->stored(self::OTHER)->findOne()->getTitle());
        self::assertNull($this->stored($this->locale())->findOne(), 'no row of the default language holds an empty title');

        $this->importCsv($this->csv([['REF', 'TITLE_FR', 'SHORT', 'PRICE', 'FAMILY'], ['LT-1', 'Casque jet', '<p>Autre chapô</p>', '10', 'Helmets']]), mapping: $mapping);

        self::assertNull($this->stored($this->locale())->findOne(), 'an update does not write one either');
    }

    private function brandAndCategoryMapping(): ImportMapping
    {
        return new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'BRAND' => new ColumnTarget(CatalogField::Brand),
            'FAMILY' => new ColumnTarget(CatalogField::Category),
        ]);
    }

    public function testABrandAndACategoryAreWrittenForAProductWhoseOnlyTitleIsInAnotherLanguageThanTheOneOfTheFile(): void
    {
        $this->importCsv($this->csv($this->frenchOnly()), mapping: $this->mappingWithoutTheDefaultLanguageTitle());
        $categoryBefore = $this->product('LT-1')->getDefaultCategoryId();

        $job = $this->importCsv($this->csv([['REF', 'BRAND', 'FAMILY'], ['LT-1', 'Marque jet', 'Casques']]), mapping: $this->brandAndCategoryMapping());

        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame(0, $job->getUnchangedRows());
        self::assertSame([], $this->reportLines($job, 'warning'));
        $product = $this->product('LT-1');
        self::assertNotNull($product->getBrandId());
        self::assertNotSame($categoryBefore, $product->getDefaultCategoryId());
        self::assertSame('Casque jet', $this->stored(self::OTHER)->findOne()->getTitle());
        self::assertNull($this->stored($this->locale())->findOne(), 'no title-less row of the default language is written');
    }

    public function testAProductWithoutATitleInAnyLanguageKeepsItsBrandAndItsCategoryAndSaysSo(): void
    {
        $this->importCsv($this->csv($this->frenchOnly()), mapping: $this->mappingWithoutTheDefaultLanguageTitle());
        $this->stored(self::OTHER)->update(['Title' => '']);
        ProductI18nTableMap::clearInstancePool();
        $categoryBefore = $this->product('LT-1')->getDefaultCategoryId();

        $job = $this->importCsv($this->csv([['REF', 'BRAND', 'FAMILY'], ['LT-1', 'Marque jet', 'Casques']]), mapping: $this->brandAndCategoryMapping());

        self::assertSame(1, $job->getUnchangedRows());
        self::assertCount(1, $this->reportLines($job, 'warning'));
        self::assertNull($this->product('LT-1')->getBrandId());
        self::assertSame($categoryBefore, $this->product('LT-1')->getDefaultCategoryId());
        self::assertSame('', (string) $this->stored(self::OTHER)->findOne()->getTitle());
    }

    public function testASimulationAcceptsATitleThatIsOnlyGivenInAnotherLanguageThanTheDefaultOne(): void
    {
        $job = $this->importCsv($this->csv($this->frenchOnly()), dryRun: true, mapping: $this->mappingWithoutTheDefaultLanguageTitle());

        self::assertSame(1, $job->getCreatedRows());
        self::assertSame(0, $job->getFailedRows());
        self::assertNull($this->product('LT-1'));
    }

    public function testTheTitleInTheDefaultLanguageStaysTheOneOfTheCreationWhenTheFileGivesBothLanguages(): void
    {
        $this->importCsv($this->csv([self::HEADER, $this->row()]), mapping: $this->mapping());

        self::assertSame('Jet helmet', $this->stored($this->locale())->findOne()->getTitle());
        self::assertSame('Casque jet', $this->stored(self::OTHER)->findOne()->getTitle());
    }

    public function testASimulationAnnouncesTheTextsThatWouldChangeAndWritesNone(): void
    {
        $this->importCsv($this->csv([self::HEADER, $this->row()]), mapping: $this->mapping());

        $job = $this->importCsv($this->csv([self::HEADER, $this->row([2 => 'Casque jet intégral', 7 => 'Autre méta'])]), dryRun: true, mapping: $this->mapping());

        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame('Casque jet', $this->stored(self::OTHER)->findOne()->getTitle());
        self::assertSame('Description méta française', $this->stored(self::OTHER)->findOne()->getMetaDescription());
    }

    public function testALanguageGivenOnlyBySearchEngineFieldsIsWrittenToo(): void
    {
        $this->importCsv($this->csv([self::HEADER, $this->row([2 => '', 3 => '', 4 => '', 6 => '', 7 => ''])]), mapping: $this->mapping());

        self::assertNull($this->stored(self::OTHER)->findOne());

        $this->importCsv($this->csv([self::HEADER, $this->row([2 => '', 3 => '', 4 => '', 6 => '', 7 => 'Seulement la méta'])]), mapping: $this->mapping());

        self::assertSame('Seulement la méta', $this->stored(self::OTHER)->findOne()->getMetaDescription());
    }
}
