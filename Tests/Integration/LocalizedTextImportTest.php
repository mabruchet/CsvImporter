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

    public function testAProductToCreateNeedsATitleInTheDefaultLanguage(): void
    {
        $job = $this->importCsv($this->csv([self::HEADER, $this->row([1 => ''])]), mapping: $this->mapping());

        self::assertSame(1, $job->getFailedRows());
        self::assertNull($this->product('LT-1'));
        self::assertStringContainsString('title', $this->reportLines($job, 'failed')[0]->getMessage());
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
