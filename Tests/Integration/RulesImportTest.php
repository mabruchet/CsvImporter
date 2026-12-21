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
use Thelia\Model\AttributeCombinationQuery;
use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\FeatureProductQuery;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductImageQuery;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

final class RulesImportTest extends IntegrationTestCase
{
    use ImportTestSupport {
        tearDown as private tearDownFiles;
    }

    private const EXAMPLE = __DIR__.'/../../Resources/example/profile-v2.json';

    /** the columns of the example profile the file has: the parent reference and the brand are produced by rules */
    private const HEADER = ['REF', 'MODELE', 'MODEL_EN', 'ACCROCHE', 'DESCRIPTIF', 'META_TITRE', 'META_DESC', 'TAILLE', 'PRIX_ACHAT', 'STOCK', 'POIDS_G', 'EAN', 'FAMILLE', 'COULEUR'];

    private array $iniBefore = [];

    protected function tearDown(): void
    {
        foreach ($this->iniBefore as $name => $value) {
            ini_set($name, $value);
        }

        $this->iniBefore = [];
        $this->tearDownFiles();

        foreach (glob(sys_get_temp_dir().'/csv-importer-rules-*') ?: [] as $entry) {
            is_dir($entry) ? array_map('unlink', glob($entry.'/*') ?: []) : null;
            is_dir($entry) ? @rmdir($entry) : @unlink($entry);
        }
    }

    private function other(): string
    {
        return 'fr_FR' === $this->locale() ? 'en_US' : 'fr_FR';
    }

    /**
     * The example profile, its two languages being the default one and another one of the shop.
     */
    private function example(): ImportMapping
    {
        $json = str_replace(['fr_FR', 'en_US'], ['@other', '@default'], (string) file_get_contents(self::EXAMPLE));
        $json = str_replace(['@other', '@default'], [$this->other(), $this->locale()], $json);

        return ImportMapping::fromJson($json);
    }

    private function line(string $reference, string $price, string $size, string $family = 'CASQUES JET'): array
    {
        return [$reference, 'CASQUE JET ABS', 'Jet helmet', 'Accroche', '<p>Description</p>', 'Meta titre', 'Meta description', $size, $price, '5', '1250', '', $family, 'NR'];
    }

    private function file(string $largePrice = '42,00'): string
    {
        return $this->csv([
            self::HEADER,
            $this->line('CA-100-S', '40,00', 'S'),
            $this->line('CA-100-M', '40,00', 'M'),
            $this->line('CA-100-L', $largePrice, 'L'),
            $this->line('CA-200-S', '10,00', 'S', 'PIECES DETACHEES'),
        ]);
    }

    private function priceOfSaleElement(string $reference): string
    {
        $saleElement = ProductSaleElementsQuery::create()->findOneByRef($reference);

        return (string) (float) ProductPriceQuery::create()->filterByProductSaleElementsId($saleElement->getId())->findOne()->getPrice();
    }

    public function testTheExampleProfileImportsAVariantProductFromAFileThatLacksTheColumnsItsRulesProduce(): void
    {
        $job = $this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->example());

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame(3, $job->getCreatedRows());
        self::assertSame(1, $job->getSkippedRows());
        self::assertSame(0, $job->getFailedRows());

        $product = $this->product('CA-100');
        self::assertNotNull($product);
        self::assertNull($this->product('CA-200'), 'the filtered line is not imported');
        self::assertSame(3, ProductSaleElementsQuery::create()->filterByProductId($product->getId())->count());
        self::assertSame('72.9', $this->priceOfSaleElement('CA-100-S'));
        self::assertSame('72.9', $this->priceOfSaleElement('CA-100-M'));
        self::assertSame('75.9', $this->priceOfSaleElement('CA-100-L'));

        $default = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(true)->find();
        self::assertCount(1, $default);
        self::assertSame('CA-100-M', $default[0]->getRef());
        self::assertEqualsWithDelta(1.25, $default[0]->getWeight(), 0.0001);

        $french = ProductI18nQuery::create()->filterById($product->getId())->filterByLocale($this->other())->findOne();
        self::assertSame('Casque jet ABS', $french->getTitle());

        self::assertSame('Acme', \Thelia\Model\BrandQuery::create()->findPk($product->getBrandId())->setLocale($this->locale())->getTitle());
        $category = \Thelia\Model\CategoryQuery::create()->findPk($product->getDefaultCategoryId());
        $category->setLocale($this->locale());
        self::assertSame('Jet', $category->getTitle());
        self::assertSame('Casques', \Thelia\Model\CategoryQuery::create()->findPk($category->getParent())->setLocale($this->locale())->getTitle());

        $colors = [];

        foreach (FeatureProductQuery::create()->filterByProductId($product->getId())->find() as $held) {
            $colors[] = FeatureAvI18nQuery::create()->filterById($held->getFeatureAvId())->filterByLocale($this->other())->findOne()->getTitle();
        }

        self::assertSame(['Noir'], array_values(array_unique($colors)));

        $skipped = $this->reportLines($job, 'skipped');
        self::assertCount(1, $skipped);
        self::assertSame(5, $skipped[0]->getLineNumber());
        self::assertStringContainsString('Family not sold', (string) $skipped[0]->getMessage());
        self::assertSame('CA-200-S', $skipped[0]->getReference());
    }

    public function testTheSimulationShowsThePriceTheRulesComputeNextToTheOneOfTheFile(): void
    {
        $job = $this->importCsv($this->file(), dryRun: true, decimalSeparator: ',', mapping: $this->example());

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertNull($this->product('CA-100'), 'a simulation writes nothing');

        $previews = array_map(static fn ($line): array => [$line->getLineNumber(), $line->getReference(), json_decode((string) $line->getMessage(), true)], $this->reportLines($job, 'info'));
        $prices = array_values(array_filter($previews, static fn (array $preview): bool => 'price' === ($preview[2]['parameters']['%target'] ?? null)));

        self::assertCount(3, $prices, 'the filtered line has no preview');
        self::assertSame('Preview, %target: %from → %to', $prices[2][2]['key']);
        self::assertSame(['%target' => 'price', '%from' => '42,00', '%to' => '75,90'], $prices[2][2]['parameters']);
        self::assertSame('CA-100-L', $prices[2][1]);
        self::assertSame('72,90', $prices[0][2]['parameters']['%to']);
    }

    public function testThePreviewIsBoundedToTheFirstLinesOfTheFile(): void
    {
        $rows = [self::HEADER];

        for ($i = 1; $i <= 14; ++$i) {
            $rows[] = $this->line(\sprintf('CA-%03d-S', $i), '40,00', 'S');
        }

        $job = $this->importCsv($this->csv($rows), dryRun: true, decimalSeparator: ',', mapping: $this->example());

        $previewed = array_unique(array_map(static fn ($line): int => $line->getLineNumber(), $this->reportLines($job, 'info')));

        self::assertCount(\CsvImporter\Import\CatalogImportRunner::PREVIEW_LINES, $previewed);
        self::assertSame(11, max($previewed));
    }

    public function testTheLinesAFilterLeavesOutDoNotUseUpThePreview(): void
    {
        $mapping = new ImportMapping(
            [
                'REF' => new ColumnTarget(CatalogField::Reference),
                'PRICE' => new ColumnTarget(CatalogField::Price),
                'FAMILY' => new ColumnTarget(CatalogField::Category),
            ],
            null,
            [
                ['type' => 'filter', 'column' => 'FAMILY', 'notIn' => ['PARTS'], 'reason' => 'Family not sold'],
                ['type' => 'coefficient', 'column' => 'PRICE', 'factor' => '2'],
            ],
        );
        $rows = [['REF', 'PRICE', 'FAMILY']];

        for ($i = 1; $i <= 12; ++$i) {
            $rows[] = [\sprintf('FL-%02d', $i), '10,00', $i <= 10 ? 'PARTS' : 'HELMETS'];
        }

        $job = $this->importCsv($this->csv($rows), dryRun: true, decimalSeparator: ',', mapping: $mapping);

        self::assertSame(10, $job->getSkippedRows());
        $previews = $this->reportLines($job, 'info');
        self::assertCount(2, $previews, 'the two lines the filter keeps are shown');
        self::assertSame('FL-11', $previews[0]->getReference());
    }

    public function testThePreviewOfAFeatureNamesTheFeature(): void
    {
        $mapping = new ImportMapping(
            [
                'REF' => new ColumnTarget(CatalogField::Reference),
                'MATERIAL' => new ColumnTarget(CatalogField::Feature, 'Material'),
                'FINISH' => new ColumnTarget(CatalogField::Feature, 'Finish'),
            ],
            null,
            [['type' => 'case', 'column' => 'MATERIAL'], ['type' => 'case', 'column' => 'FINISH']],
        );

        $job = $this->importCsv($this->csv([['REF', 'MATERIAL', 'FINISH'], ['FT-1', 'COTTON', 'MATT']]), dryRun: true, mapping: $mapping);

        $named = array_map(static fn ($line): array => json_decode((string) $line->getMessage(), true), $this->reportLines($job, 'info'));

        self::assertCount(2, $named);
        self::assertSame('Preview, %target "%name": %from → %to', $named[0]['key']);
        self::assertSame(['Material', 'Finish'], array_map(static fn (array $message): string => $message['parameters']['%name'], $named));
    }

    public function testASimulationWithoutRuleAndARealImportShowNoPreview(): void
    {
        $mapping = new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'TITLE' => new ColumnTarget(CatalogField::Title),
            'PRICE' => new ColumnTarget(CatalogField::Price),
        ]);
        $file = $this->csv([['REF', 'TITLE', 'PRICE'], ['PV-1', 'Plain', '5,00']]);

        self::assertSame([], $this->reportLines($this->importCsv($file, dryRun: true, decimalSeparator: ',', mapping: $mapping), 'info'));
        self::assertSame([], $this->reportLines($this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->example()), 'info'));
    }

    public function testAReimportWithANewPriceUpdatesOnlyTheCombinationItChanges(): void
    {
        $this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->example());
        $before = [];

        foreach (['CA-100-S', 'CA-100-M'] as $reference) {
            $saleElement = ProductSaleElementsQuery::create()->findOneByRef($reference);
            $before[$reference] = [$saleElement->getId(), $this->priceOfSaleElement($reference), $saleElement->getUpdatedAt()?->format('c')];
        }

        $job = $this->importCsv($this->file('45,00'), decimalSeparator: ',', mapping: $this->example());

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame(2, $job->getUnchangedRows());
        self::assertSame(1, $job->getSkippedRows());
        self::assertSame('81.9', $this->priceOfSaleElement('CA-100-L'));

        foreach ($before as $reference => [$id, $price]) {
            self::assertSame($id, ProductSaleElementsQuery::create()->findOneByRef($reference)->getId());
            self::assertSame($price, $this->priceOfSaleElement($reference), $reference);
        }

        self::assertSame(3, AttributeCombinationQuery::create()->filterByProductSaleElementsId(
            array_map(static fn ($saleElement): int => $saleElement->getId(), ProductSaleElementsQuery::create()->filterByProductId($this->product('CA-100')->getId())->find()->getData()),
        )->count());
    }

    public function testAColumnTheRulesDoNotProduceIsStillRequiredInTheFile(): void
    {
        $header = self::HEADER;
        unset($header[array_search('MODELE', $header, true)]);

        $job = $this->importCsv($this->csv([array_values($header), ['CA-100-S', 'Jet helmet', 'Accroche', '<p>D</p>', 'M', 'M', 'S', '40,00', '5', '1250', '', 'CASQUES JET', 'NR']]), decimalSeparator: ',', mapping: $this->example());

        self::assertSame('failed', $job->getStatus());
        self::assertNull($this->product('CA-100'));
    }

    public function testARegularExpressionThatBacktracksTooMuchFailsItsLineAndTheOthersAreImported(): void
    {
        $this->iniBefore = ['pcre.jit' => (string) \ini_get('pcre.jit'), 'pcre.backtrack_limit' => (string) \ini_get('pcre.backtrack_limit')];
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '100');

        $mapping = new ImportMapping(
            [
                'REF' => new ColumnTarget(CatalogField::Reference),
                'TITLE' => new ColumnTarget(CatalogField::Title),
                'PRICE' => new ColumnTarget(CatalogField::Price),
                'FAMILY' => new ColumnTarget(CatalogField::Category),
            ],
            null,
            [['type' => 'regex', 'column' => 'TITLE', 'pattern' => '/^(a+)+$/', 'replacement' => 'x']],
        );

        $job = $this->importCsv($this->csv([
            ['REF', 'TITLE', 'PRICE', 'FAMILY'],
            ['RX-1', 'Fine', '5', 'Rules'],
            ['RX-2', str_repeat('a', 40).'b', '5', 'Rules'],
            ['RX-3', 'Fine too', '5', 'Rules'],
        ]), mapping: $mapping);

        self::assertSame('done', $job->getStatus());
        self::assertSame(2, $job->getCreatedRows());
        self::assertSame(1, $job->getFailedRows());
        self::assertNotNull($this->product('RX-1'));
        self::assertNull($this->product('RX-2'));
        self::assertNotNull($this->product('RX-3'));

        $failed = $this->reportLines($job, 'failed');
        self::assertSame(3, $failed[0]->getLineNumber());
        self::assertStringContainsString('regular expression', (string) $failed[0]->getMessage());
    }

    public function testTheImageOfALineIsReadFromTheCellsTheRulesProduceAndALeftOutLineHasNone(): void
    {
        $directory = sys_get_temp_dir().'/csv-importer-rules-'.bin2hex(random_bytes(4));
        mkdir($directory, 0o700);
        file_put_contents($directory.'/pic.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true));
        $this->imagesDirectory = $directory;

        $mapping = new ImportMapping(
            [
                'REF' => new ColumnTarget(CatalogField::Reference),
                'TITLE' => new ColumnTarget(CatalogField::Title),
                'PRICE' => new ColumnTarget(CatalogField::Price),
                'FAMILY' => new ColumnTarget(CatalogField::Category),
                'IMAGE' => new ColumnTarget(CatalogField::Image),
            ],
            null,
            [
                ['type' => 'filter', 'column' => 'TITLE', 'in' => ['Sold'], 'reason' => 'Not sold'],
                ['type' => 'regex', 'column' => 'IMAGE', 'pattern' => '/^photos\/(.+)$/', 'replacement' => '$1'],
            ],
        );

        $job = $this->importCsv($this->csv([
            ['REF', 'TITLE', 'PRICE', 'FAMILY', 'IMAGE'],
            ['IM-1', 'Sold', '5', 'Rules', 'photos/pic.png'],
            ['IM-2', 'Left out', '5', 'Rules', 'photos/pic.png'],
        ]), mapping: $mapping);

        self::assertSame('done', $job->getStatus());
        self::assertSame(1, $job->getCreatedRows());
        self::assertSame(1, $job->getSkippedRows());
        self::assertSame(1, ProductImageQuery::create()->filterByProductId($this->product('IM-1')->getId())->count(), 'the path the rule rewrote is the one that is read');
        self::assertNull($this->product('IM-2'));
    }
}
