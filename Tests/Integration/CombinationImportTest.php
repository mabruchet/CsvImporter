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

use CsvImporter\Command\ExportCatalogCommand;
use CsvImporter\Export\CatalogExporter;
use CsvImporter\Import\ImportMode;
use CsvImporter\Lookup\CatalogLookup;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\DefaultCombination;
use CsvImporter\Mapping\Grouping;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Report\Refusal;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Thelia\Domain\Catalog\Brand\BrandFacade;
use Thelia\Domain\Catalog\Category\CategoryFacade;
use Thelia\Domain\Catalog\Product\Identifier\Gtin;
use Thelia\Model\AttributeAvI18nQuery;
use Thelia\Model\AttributeCombinationQuery;
use Thelia\Model\AttributeTemplateQuery;
use Thelia\Model\ProductImageQuery;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

final class CombinationImportTest extends IntegrationTestCase
{
    use ImportTestSupport;

    private const EXAMPLE = __DIR__.'/../../Resources/example/variants-example.csv';
    private const PARENT = 'CA-100';
    private const REFERENCES = ['CA-100-S', 'CA-100-M', 'CA-100-L', 'CA-100-XL'];

    /**
     * The shipped example, with the columns a real file also carries.
     *
     * @param array<string, string> $prices the price of a reference, written as in the file
     * @param list<string>          $order  the references, in the order of the lines
     */
    private function file(array $prices = [], array $order = ['CA-100-S', 'CA-100-M', 'CA-100-L'], bool $withParent = false, string $size = ''): string
    {
        $example = [];
        $header = null;

        foreach (array_filter(explode("\n", (string) file_get_contents(self::EXAMPLE))) as $line) {
            $cells = explode(';', $line);
            null === $header ? $header = $cells : $example[$cells[0]] = $cells;
        }

        self::assertSame(['REF', 'MODELE', 'TAILLE', 'PRIX'], $header, 'The shipped example changed');

        $rows = [[...$header, 'CATEGORIE', 'PARENT', 'STOCK', 'EAN']];

        foreach ($order as $position => $reference) {
            $cells = $example[$reference] ?? [$reference, 'Casque Jet', '' === $size ? 'XL' : $size, '80,00'];
            $cells[3] = $prices[$reference] ?? $cells[3];
            $rows[] = [...$cells, 'Casques test', $withParent ? self::PARENT : '', (string) (5 + $position), $this->ean($position)];
        }

        return $this->csv($rows);
    }

    private function ean(int $position): string
    {
        $base = '40063813'.str_pad((string) (700 + $position), 4, '0', \STR_PAD_LEFT);

        return $base.Gtin::checkDigitOf($base);
    }

    private function mapping(bool $withParent = false, array $preferred = ['M', '38', '42'], bool $withDefaultRule = true): ImportMapping
    {
        $targets = [
            'REF' => new ColumnTarget(CatalogField::Reference),
            'MODELE' => new ColumnTarget(CatalogField::Title),
            'TAILLE' => new ColumnTarget(CatalogField::Attribute, 'Taille'),
            'PRIX' => new ColumnTarget(CatalogField::Price),
            'CATEGORIE' => new ColumnTarget(CatalogField::Category),
            'STOCK' => new ColumnTarget(CatalogField::Stock),
            'EAN' => new ColumnTarget(CatalogField::Ean),
        ];

        if ($withParent) {
            $targets['PARENT'] = new ColumnTarget(CatalogField::ProductReference);
        }

        return new ImportMapping($targets, null, [], $withParent ? new Grouping('PARENT') : new Grouping(null, ['MODELE'], 'CA-'), $withDefaultRule ? new DefaultCombination('Taille', $preferred) : null);
    }

    private function parentReference(bool $withParent): string
    {
        return $withParent ? self::PARENT : (new Grouping(null, ['MODELE'], 'CA-'))->parentReferenceOf(['MODELE' => 'Casque Jet']);
    }

    /**
     * @return array<string, array{id: int, product: int, price: string, stock: float, ean: ?string, default: bool, values: array<int, int>}>
     */
    private function snapshot(): array
    {
        $snapshot = [];

        foreach (ProductSaleElementsQuery::create()->filterByRef(self::REFERENCES, Criteria::IN)->orderByRef()->find() as $saleElement) {
            $values = [];

            foreach (AttributeCombinationQuery::create()->filterByProductSaleElementsId($saleElement->getId())->find() as $held) {
                $values[(int) $held->getAttributeId()] = (int) $held->getAttributeAvId();
            }

            $snapshot[$saleElement->getRef()] = [
                'id' => $saleElement->getId(),
                'product' => $saleElement->getProductId(),
                'price' => (string) (float) ProductPriceQuery::create()->filterByProductSaleElementsId($saleElement->getId())->findOne()?->getPrice(),
                'stock' => (float) $saleElement->getQuantity(),
                'ean' => $saleElement->getEanCode(),
                'default' => (bool) $saleElement->getIsDefault(),
                'values' => $values,
            ];
        }

        return $snapshot;
    }

    private function defaultReferences(): array
    {
        return array_keys(array_filter($this->snapshot(), static fn (array $saleElement): bool => $saleElement['default']));
    }

    private function productIds(): array
    {
        return array_values(array_unique(array_column($this->snapshot(), 'product')));
    }

    private function assertTheExampleIsImported(bool $withParent): void
    {
        $job = $this->importCsv($this->file(withParent: $withParent), decimalSeparator: ',', mapping: $this->mapping($withParent));

        self::assertSame('done', $job->getStatus());
        self::assertSame(3, $job->getCreatedRows());
        self::assertSame(0, $job->getFailedRows());

        $product = $this->product($this->parentReference($withParent));
        self::assertNotNull($product);
        self::assertSame('Casque Jet', $product->getTitle());

        $snapshot = $this->snapshot();
        self::assertSame(['CA-100-L', 'CA-100-M', 'CA-100-S'], array_keys($snapshot));
        self::assertSame(['72.9', '72.9', '75.9'], [$snapshot['CA-100-S']['price'], $snapshot['CA-100-M']['price'], $snapshot['CA-100-L']['price']]);
        self::assertSame([$product->getId()], $this->productIds());
        self::assertSame(['CA-100-M'], $this->defaultReferences());

        $titles = [];

        foreach ($snapshot as $reference => $saleElement) {
            self::assertCount(1, $saleElement['values']);
            $titles[$reference] = AttributeAvI18nQuery::create()->filterById(array_values($saleElement['values'])[0])->filterByLocale($this->locale())->findOne()->getTitle();
        }

        self::assertSame(['CA-100-L' => 'L', 'CA-100-M' => 'M', 'CA-100-S' => 'S'], $titles);
    }

    public function testItCreatesOneProductWithOneSaleElementPerLineWhenTheReferenceIsGenerated(): void
    {
        $this->assertTheExampleIsImported(false);
    }

    public function testItCreatesOneProductWithOneSaleElementPerLineWhenAColumnHoldsTheParent(): void
    {
        $this->assertTheExampleIsImported(true);
    }

    public function testAReimportUpdatesTheSaleElementThatChangedAndLeavesTheOthersAlone(): void
    {
        $this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->mapping());
        $before = $this->snapshot();

        $job = $this->importCsv($this->file(['CA-100-L' => '81,90']), decimalSeparator: ',', mapping: $this->mapping());

        self::assertSame(['unchanged', 'unchanged', 'updated'], $this->outcomes());
        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame(2, $job->getUnchangedRows());
        self::assertSame(0, $job->getCreatedRows());

        $after = $this->snapshot();
        self::assertSame('81.9', $after['CA-100-L']['price']);
        self::assertSame($before['CA-100-S'], $after['CA-100-S']);
        self::assertSame($before['CA-100-M'], $after['CA-100-M']);
        self::assertSame([...$before['CA-100-L'], 'price' => '81.9'], $after['CA-100-L']);
        self::assertCount(1, $this->productIds());
        self::assertSame(['CA-100-M'], $this->defaultReferences());
    }

    public function testTheLinesOfAProductNeedNotFollowEachOther(): void
    {
        $this->importCsv($this->file(order: ['CA-100-L', 'CA-100-S', 'CA-100-M']), decimalSeparator: ',', mapping: $this->mapping());

        $snapshot = $this->snapshot();
        self::assertSame(['CA-100-L', 'CA-100-M', 'CA-100-S'], array_keys($snapshot));
        self::assertCount(1, $this->productIds());
        self::assertSame(['CA-100-M'], $this->defaultReferences());

        $job = $this->importCsv($this->file(['CA-100-L' => '81,90'], order: ['CA-100-L', 'CA-100-S', 'CA-100-M']), decimalSeparator: ',', mapping: $this->mapping());

        self::assertSame(['updated', 'unchanged', 'unchanged'], $this->outcomes());
        self::assertSame(0, $job->getCreatedRows());
    }

    public function testAReferenceRepeatedInTheFileIsSkippedWithItsReason(): void
    {
        $job = $this->importCsv($this->file(order: ['CA-100-S', 'CA-100-M', 'CA-100-M', 'CA-100-L']), decimalSeparator: ',', mapping: $this->mapping());

        self::assertSame(['created', 'created', 'skipped', 'created'], $this->outcomes());
        self::assertSame(1, $job->getSkippedRows());
        self::assertStringContainsString('3', $this->reportLines($job, 'skipped')[0]->getMessage());
        self::assertCount(3, $this->snapshot());
    }

    public function testTheSimulationCountsWhatTheImportWillDoAndWritesNothing(): void
    {
        $simulation = $this->importCsv($this->file(), dryRun: true, decimalSeparator: ',', mapping: $this->mapping());

        self::assertSame(3, $simulation->getCreatedRows());
        self::assertSame([], $this->snapshot());
        self::assertNull($this->product($this->parentReference(false)));

        $this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->mapping());
        $before = $this->snapshot();

        $simulation = $this->importCsv($this->file(['CA-100-L' => '81,90']), dryRun: true, decimalSeparator: ',', mapping: $this->mapping());

        self::assertSame(1, $simulation->getUpdatedRows());
        self::assertSame(2, $simulation->getUnchangedRows());
        self::assertSame(0, $simulation->getCreatedRows());
        self::assertSame($before, $this->snapshot());
    }

    public function testASaleElementThatHoldsAnotherCombinationThanTheFileKeepsItAndWarns(): void
    {
        $this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->mapping());
        $before = $this->snapshot();

        $csv = str_replace('CA-100-L;Casque Jet;L;', 'CA-100-L;Casque Jet;XXL;', $this->file(['CA-100-L' => '81,90']));
        $job = $this->importCsv($csv, decimalSeparator: ',', mapping: $this->mapping());

        self::assertSame('updated', $this->outcomes()[2]);
        self::assertCount(1, $this->reportLines($job, 'warning'));
        self::assertSame($before['CA-100-L']['values'], $this->snapshot()['CA-100-L']['values']);
        self::assertSame('81.9', $this->snapshot()['CA-100-L']['price']);
    }

    public function testAValueNoSaleElementTakesIsNeitherCreatedNorAnnounced(): void
    {
        $this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->mapping());
        $values = AttributeAvI18nQuery::create()->count();
        $csv = str_replace('CA-100-L;Casque Jet;L;', 'CA-100-L;Casque Jet;XXL;', $this->file());

        foreach ([true, false] as $dryRun) {
            $job = $this->importCsv($csv, dryRun: $dryRun, decimalSeparator: ',', mapping: $this->mapping());

            self::assertCount(1, $this->reportLines($job, 'warning'));
            self::assertSame([], $this->reportLines($job, 'creation'));
        }

        self::assertSame($values, AttributeAvI18nQuery::create()->count());
    }

    public function testTheExportSaysWhichProductsItLeavesOutWithoutSayingTheImportCannotReadThem(): void
    {
        $this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->mapping());
        $path = sys_get_temp_dir().'/csv-importer-export-'.bin2hex(random_bytes(6)).'.csv';
        $this->temporaryFiles[] = $path;
        $command = new ExportCatalogCommand(new CatalogExporter());
        $command->setContainer(static::getContainer());
        $tester = new CommandTester($command);

        $tester->execute(['file' => $path]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());

        self::assertStringContainsString('the export covers simple products only', (string) $display);
        self::assertStringNotContainsString('imports simple products only', (string) $display);
    }

    public function testANewReferenceWithTheValuesOfAnExistingCombinationIsRefused(): void
    {
        $this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->mapping());

        $job = $this->importCsv($this->file(order: ['CA-100-XL'], size: 'L'), decimalSeparator: ',', mapping: $this->mapping());

        self::assertSame(1, $job->getFailedRows());
        self::assertStringContainsString('CA-100-L', $this->reportLines($job, 'failed')[0]->getMessage());
        self::assertCount(3, $this->snapshot());
    }

    private function withoutAttributeMapping(): ImportMapping
    {
        return new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'PARENT' => new ColumnTarget(CatalogField::ProductReference),
            'TITLE' => new ColumnTarget(CatalogField::Title),
            'PRICE' => new ColumnTarget(CatalogField::Price),
            'FAMILY' => new ColumnTarget(CatalogField::Category),
        ], null, [], new Grouping('PARENT'));
    }

    /**
     * @return list<string> the reference of each sale element of the product, with its price
     */
    private function saleElementsOf(string $parent): array
    {
        $found = [];

        foreach (ProductSaleElementsQuery::create()->filterByProductId($this->product($parent)->getId())->orderByRef()->find() as $saleElement) {
            $found[] = $saleElement->getRef().'='.(float) ProductPriceQuery::create()->filterByProductSaleElementsId($saleElement->getId())->findOne()?->getPrice();
        }

        return $found;
    }

    public function testTwoLinesWithoutAttributeNeverShareTheSaleElementOfTheirProduct(): void
    {
        $csv = $this->csv([
            ['REF', 'PARENT', 'TITLE', 'PRICE', 'FAMILY'],
            ['RVW-1', 'RVW', 'Plain', '10,00', 'Casques test'],
            ['RVW-2', 'RVW', 'Plain', '20,00', 'Casques test'],
        ]);

        $job = $this->importCsv($csv, decimalSeparator: ',', mapping: $this->withoutAttributeMapping());

        self::assertSame(['created', 'failed'], $this->outcomes());
        self::assertSame(1, $job->getFailedRows());
        self::assertStringContainsString('RVW-1', $this->reportLines($job, 'failed')[0]->getMessage());
        self::assertSame(['RVW-1=10'], $this->saleElementsOf('RVW'), 'the second line did not rename nor overwrite the first');

        $this->importCsv($csv, decimalSeparator: ',', mapping: $this->withoutAttributeMapping());

        self::assertSame(['RVW-1=10'], $this->saleElementsOf('RVW'), 'a reimport does not flip it either');
    }

    public function testACombinationNeverTakesOverTheSaleElementOfAProductThatHasNone(): void
    {
        $plain = new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'MODELE' => new ColumnTarget(CatalogField::Title),
            'PRIX' => new ColumnTarget(CatalogField::Price),
            'CATEGORIE' => new ColumnTarget(CatalogField::Category),
        ]);
        $this->importCsv($this->csv([['REF', 'MODELE', 'PRIX', 'CATEGORIE'], [self::PARENT, 'Casque Jet', '80,00', 'Casques test']]), decimalSeparator: ',', mapping: $plain);

        $job = $this->importCsv($this->file(order: ['CA-100-S'], withParent: true), decimalSeparator: ',', mapping: $this->mapping(true));

        self::assertSame(1, $job->getFailedRows());
        self::assertStringContainsString(self::PARENT, $this->reportLines($job, 'failed')[0]->getMessage());
        self::assertSame([self::PARENT.'=80'], $this->saleElementsOf(self::PARENT), 'the sale element keeps its reference and its price');
        self::assertSame([], $this->snapshot());
    }

    public function testALineWithoutValueIsRefusedOnAProductThatHasCombinations(): void
    {
        $this->importCsv($this->file(order: ['CA-100-S', 'CA-100-M']), decimalSeparator: ',', mapping: $this->mapping());
        $before = $this->snapshot();

        $csv = str_replace('CA-100-XL;Casque Jet;XL;', 'CA-100-XL;Casque Jet;;', $this->file(order: ['CA-100-XL']));
        $job = $this->importCsv($csv, decimalSeparator: ',', mapping: $this->mapping());

        self::assertSame(1, $job->getFailedRows());
        self::assertSame($before, $this->snapshot());
        self::assertCount(2, ProductSaleElementsQuery::create()->filterByProductId($this->product($this->parentReference(false))->getId())->find());
    }

    public function testASaleElementThatBelongsToAnotherProductThanTheParentOfTheLineIsNeverWritten(): void
    {
        $this->importCsv($this->file(withParent: true), decimalSeparator: ',', mapping: $this->mapping(true));
        $before = $this->snapshot();

        $csv = str_replace(';Casques test;CA-100;', ';Casques test;CA-OTHER;', $this->file(['CA-100-L' => '99,00'], order: ['CA-100-L'], withParent: true));
        $job = $this->importCsv($csv, decimalSeparator: ',', mapping: $this->mapping(true));

        self::assertSame(['failed'], $this->outcomes());
        $message = $this->reportLines($job, 'failed')[0]->getMessage();
        self::assertStringContainsString('CA-100-L', $message);
        self::assertStringContainsString('CA-OTHER', $message);
        self::assertSame($before, $this->snapshot(), 'the product that owns the reference is not touched');
        self::assertNull($this->product('CA-OTHER'), 'the parent of the line is not created either');

        $simulation = $this->importCsv($csv, dryRun: true, decimalSeparator: ',', mapping: $this->mapping(true));

        self::assertSame(1, $simulation->getFailedRows());
    }

    public function testASaleElementIsAddedToAProductThatAlreadyExists(): void
    {
        $this->importCsv($this->file(), decimalSeparator: ',', mapping: $this->mapping());

        $job = $this->importCsv($this->file(order: ['CA-100-XL'], size: 'XL'), decimalSeparator: ',', mapping: $this->mapping());

        self::assertSame(1, $job->getCreatedRows());
        self::assertCount(4, $this->snapshot());
        self::assertCount(1, $this->productIds());
        self::assertSame(['CA-100-M'], $this->defaultReferences());
    }

    public function testTheModeDecidesWhatBecomesOfASaleElementThatDoesOrDoesNotExist(): void
    {
        $this->importCsv($this->file(order: ['CA-100-S', 'CA-100-M']), decimalSeparator: ',', mapping: $this->mapping());

        $this->importCsv($this->file(), ImportMode::UpdateOnly, decimalSeparator: ',', mapping: $this->mapping());
        self::assertSame(['unchanged', 'unchanged', 'skipped'], $this->outcomes());
        self::assertCount(2, $this->snapshot());

        $this->importCsv($this->file(), ImportMode::CreateOnly, decimalSeparator: ',', mapping: $this->mapping());
        self::assertSame(['skipped', 'skipped', 'created'], $this->outcomes());
        self::assertCount(3, $this->snapshot());
    }

    public function testWithoutAListedValueTheFirstSaleElementStaysTheDefaultOne(): void
    {
        $this->importCsv($this->file(order: ['CA-100-L', 'CA-100-S', 'CA-100-M']), decimalSeparator: ',', mapping: $this->mapping(preferred: []));

        self::assertSame(['CA-100-L'], $this->defaultReferences());
    }

    public function testTheBetterRankedValueBecomesTheDefaultOneWhateverTheOrderOfTheLines(): void
    {
        $this->importCsv($this->file(order: ['CA-100-M', 'CA-100-S', 'CA-100-L']), decimalSeparator: ',', mapping: $this->mapping());
        self::assertSame(['CA-100-M'], $this->defaultReferences());

        $this->importCsv($this->file(order: ['CA-100-S', 'CA-100-L', 'CA-100-M']), decimalSeparator: ',', mapping: $this->mapping(preferred: ['L', 'M']));
        self::assertSame(['CA-100-L'], $this->defaultReferences());
    }

    public function testTheAttributeJoinsTheTemplateOfTheProduct(): void
    {
        $csv = str_replace('CATEGORIE;', 'CATEGORIE;GABARIT;', $this->file());
        $csv = (string) preg_replace('/Casques test;/', 'Casques test;Gabarit casques;', $csv);
        $mapping = $this->mapping();
        $mapping = new ImportMapping([...$mapping->targets, 'GABARIT' => new ColumnTarget(CatalogField::Template)], null, [], $mapping->grouping, $mapping->defaultCombination);

        $this->importCsv($csv, decimalSeparator: ',', mapping: $mapping);

        $product = $this->product($this->parentReference(false));
        self::assertNotNull($product->getTemplateId());
        self::assertSame(1, AttributeTemplateQuery::create()->filterByTemplateId($product->getTemplateId())->count());
        self::assertCount(3, $this->snapshot());
    }

    public function testAnAttributeOrAValueThatIsMissingIsRefusedWhenTheImportMayNotCreateReferences(): void
    {
        $container = static::getContainer();
        $lookup = new CatalogLookup($container->get(CategoryFacade::class), $container->get(BrandFacade::class), $container->get('event_dispatcher'), $this->locale(), false, false);

        try {
            $lookup->attribute('Taille absente');
            self::fail('A missing attribute must be refused');
        } catch (Refusal $refusal) {
            self::assertSame('The %kind "%name" does not exist', $refusal->report->key);
        }

        $creating = new CatalogLookup($container->get(CategoryFacade::class), $container->get(BrandFacade::class), $container->get('event_dispatcher'), $this->locale(), false, true);
        $attribute = $creating->attribute('Taille créée');
        $value = $creating->attributeValue('Taille créée', $attribute, 'XS');
        $creating->commit();

        self::assertNotNull($value->id);

        $refusing = new CatalogLookup($container->get(CategoryFacade::class), $container->get(BrandFacade::class), $container->get('event_dispatcher'), $this->locale(), false, false);
        self::assertSame($value->id, $refusing->attributeValue('Taille créée', $refusing->attribute('Taille créée'), 'XS')->id);

        $this->expectException(Refusal::class);
        $refusing->attributeValue('Taille créée', $refusing->attribute('Taille créée'), 'XXS');
    }

    public function testTheImageOfASaleElementLineGoesToItsProductOnce(): void
    {
        $requests = [];
        $this->imageClient = new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $url;

            return new MockResponse(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true), ['http_code' => 200]);
        });
        $csv = (string) preg_replace('/\n(CA-100-[SML];[^\n]*)/', "\n$1;https://cdn.example.com/helmet.png", str_replace('EAN', 'EAN;IMAGE', $this->file()));
        $mapping = $this->mapping();
        $mapping = new ImportMapping([...$mapping->targets, 'IMAGE' => new ColumnTarget(CatalogField::Image)], null, [], $mapping->grouping, $mapping->defaultCombination);

        $this->importCsv($csv, decimalSeparator: ',', mapping: $mapping);

        $product = $this->product($this->parentReference(false));
        self::assertSame(1, ProductImageQuery::create()->filterByProductId($product->getId())->count());
        self::assertSame(['https://cdn.example.com/helmet.png'], array_values(array_unique($requests)));
    }

    public function testAProfileWithoutAttributeNorGroupingKeepsUpdatingAProductByItsOwnReference(): void
    {
        $header = ['Référence', 'Désignation', 'Prix HT', 'Famille'];
        $this->importCsv($this->csv([$header, ['CA-100-S', 'Casque simple', '10', 'Casques test']]));
        $product = $this->product('CA-100-S');
        $this->createFixtureFactory()->productSaleElement($product, ['ref' => 'CA-100-M']);

        $job = $this->importCsv($this->csv([['Référence', 'Prix HT'], ['CA-100-M', '25']]));

        self::assertSame(['updated'], $this->outcomes());
        self::assertSame(0, $job->getFailedRows());
        self::assertSame(['CA-100-M' => '25', 'CA-100-S' => '10'], array_map(static fn (array $saleElement): string => $saleElement['price'], $this->snapshot()));

        $job = $this->importCsv($this->csv([['Référence', 'Prix HT'], ['CA-100-S', '12']]));

        self::assertSame(1, $job->getFailedRows());
        self::assertSame('10', $this->snapshot()['CA-100-S']['price']);
    }
}
