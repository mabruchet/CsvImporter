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

use CsvImporter\Event\FieldWriteEvent;
use CsvImporter\Event\RowWrittenEvent;
use CsvImporter\Import\ImportMode;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\ImportMapping;
use Thelia\Domain\Catalog\Product\Identifier\Gtin;
use Thelia\Model\BrandI18nQuery;
use Thelia\Model\CategoryI18nQuery;
use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\TemplateI18nQuery;
use Thelia\Test\IntegrationTestCase;

final class FieldEventsTest extends IntegrationTestCase
{
    use ImportTestSupport {
        tearDown as private tearDownFiles;
    }

    private const HEADER = ['REF', 'TITLE', 'TITLE_OTHER', 'SHORT', 'LONG', 'LONG_OTHER', 'META_TITLE', 'META_DESC', 'PRICE', 'STOCK', 'WEIGHT', 'EAN', 'FAMILY', 'BRAND', 'TEMPLATE', 'COLOR'];

    /** @var list<FieldWriteEvent> */
    private array $fieldEvents = [];

    /** @var list<RowWrittenEvent> */
    private array $writtenEvents = [];

    /** @var (callable(FieldWriteEvent): ?string)|null */
    private $refusal;

    /** @var (callable(FieldWriteEvent): ?string)|null */
    private $keeping;

    private ?\Closure $fieldListener = null;
    private ?\Closure $writtenListener = null;

    protected function setUp(): void
    {
        parent::setUp();

        $dispatcher = static::getContainer()->get('event_dispatcher');
        $this->fieldListener = function (FieldWriteEvent $event): void {
            $this->fieldEvents[] = $event;
            $reason = null === $this->refusal ? null : ($this->refusal)($event);
            null === $reason || $event->refuse($reason);
            $kept = null === $this->keeping ? null : ($this->keeping)($event);
            null === $kept || $event->keep($kept);
        };
        $this->writtenListener = function (RowWrittenEvent $event): void {
            $this->writtenEvents[] = $event;
        };
        $dispatcher->addListener(FieldWriteEvent::class, $this->fieldListener, 1000);
        $dispatcher->addListener(RowWrittenEvent::class, $this->writtenListener);
    }

    protected function tearDown(): void
    {
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->removeListener(FieldWriteEvent::class, $this->fieldListener);
        $dispatcher->removeListener(RowWrittenEvent::class, $this->writtenListener);
        $this->tearDownFiles();
    }

    private function other(): string
    {
        return 'fr_FR' === $this->locale() ? 'en_US' : 'fr_FR';
    }

    private function mapping(): ImportMapping
    {
        return new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'TITLE' => new ColumnTarget(CatalogField::Title),
            'TITLE_OTHER' => new ColumnTarget(CatalogField::Title, null, $this->other()),
            'SHORT' => new ColumnTarget(CatalogField::Chapo),
            'LONG' => new ColumnTarget(CatalogField::Description),
            'LONG_OTHER' => new ColumnTarget(CatalogField::Description, null, $this->other()),
            'META_TITLE' => new ColumnTarget(CatalogField::MetaTitle),
            'META_DESC' => new ColumnTarget(CatalogField::MetaDescription),
            'PRICE' => new ColumnTarget(CatalogField::Price),
            'STOCK' => new ColumnTarget(CatalogField::Stock),
            'WEIGHT' => new ColumnTarget(CatalogField::Weight),
            'EAN' => new ColumnTarget(CatalogField::Ean),
            'FAMILY' => new ColumnTarget(CatalogField::Category),
            'BRAND' => new ColumnTarget(CatalogField::Brand),
            'TEMPLATE' => new ColumnTarget(CatalogField::Template),
            'COLOR' => new ColumnTarget(CatalogField::Feature, 'Color'),
        ]);
    }

    private function ean(int $number): string
    {
        $base = '40063813'.str_pad((string) (900 + $number), 4, '0', \STR_PAD_LEFT);

        return $base.Gtin::checkDigitOf($base);
    }

    private function first(array $overrides = []): array
    {
        return array_replace([
            'EV-1', 'Mug one', 'Tasse un', 'Short one', '<p>Long <b>one</b></p>', '<p>Longue un</p>', 'Meta one', 'Meta desc one',
            '10,50', '6', '1,25', $this->ean(1), 'Events One > Kitchen One', 'Brand Events One', 'Template Events', 'Rouge|Bleu',
        ], $overrides);
    }

    private function second(array $overrides = []): array
    {
        return array_replace([
            'EV-1', 'Mug two', 'Tasse deux', 'Short two', '<p>Long <i>two</i></p>', '<p>Longue deux</p>', 'Meta two', 'Meta desc two',
            '12,00', '7', '2', $this->ean(2), 'Events Two > Kitchen Two', 'Brand Events Two', 'Template Events', 'Vert',
        ], $overrides);
    }

    /**
     * @param list<string> $row
     */
    private function importRow(array $row, bool $dryRun = false, ImportMode $mode = ImportMode::CreateOrUpdate): \CsvImporter\Model\CsvImporterJob
    {
        $this->fieldEvents = [];
        $this->writtenEvents = [];

        return $this->importCsv($this->csv([self::HEADER, $row]), $mode, $dryRun, ',', $this->mapping());
    }

    /**
     * @param list<FieldWriteEvent|array{field: string, name: ?string, locale: ?string}> $events
     *
     * @return list<string>
     */
    private function keysOf(array $events): array
    {
        $keys = array_map(static fn ($event): string => \is_array($event) ? $event['field'].'|'.$event['name'].'|'.$event['locale'] : $event->field.'|'.$event->name.'|'.$event->locale, $events);
        sort($keys);

        return $keys;
    }

    /**
     * @return array<string, ?string>
     */
    private function writtenValues(RowWrittenEvent $event): array
    {
        $values = [];

        foreach ($event->writtenFields as $written) {
            $values[$written['field'].'|'.$written['name'].'|'.$written['locale']] = $written['value'];
        }

        return $values;
    }

    /**
     * @return array<string, ?string>
     */
    private function storedValues(): array
    {
        $values = [];

        foreach ($this->fieldEvents as $event) {
            $values[$event->field.'|'.$event->name.'|'.$event->locale] = $event->storedValue;
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function everyFieldButTheTemplate(): array
    {
        $default = $this->locale();
        $other = $this->other();
        $keys = [
            "title||$default", "title||$other", "chapo||$default", "description||$default", "description||$other",
            "meta_title||$default", "meta_description||$default", 'price||', 'stock||', 'weight||', 'ean||', 'category||', 'brand||',
            "feature|Color|$default",
        ];
        sort($keys);

        return $keys;
    }

    public function testNothingIsAskedWhenTheImportCreatesTheProductAndEveryFieldItSetsIsAnnounced(): void
    {
        $job = $this->importRow($this->first());

        self::assertSame(1, $job->getCreatedRows());
        self::assertSame([], $this->fieldEvents, 'a created product has nothing to protect');
        self::assertCount(1, $this->writtenEvents);

        $event = $this->writtenEvents[0];
        $product = $this->product('EV-1');
        self::assertSame($job->getId(), $event->jobId);
        self::assertSame((int) $job->getProfileId(), $event->profileId);
        self::assertSame(2, $event->lineNumber);
        self::assertSame($product->getId(), $event->productId);
        self::assertTrue($event->productCreated);
        self::assertSame('EV-1', $event->cells['REF']);
        self::assertGreaterThan(0, $event->productSaleElementsId);

        $expected = $this->everyFieldButTheTemplate();
        $expected[] = 'template||';
        sort($expected);
        self::assertSame($expected, $this->keysOf($event->writtenFields));

        $values = $this->writtenValues($event);
        self::assertSame('Mug one', $values['title||'.$this->locale()]);
        self::assertSame('10.5', $values['price||']);
        self::assertSame('6', $values['stock||']);
        self::assertSame('1.25', $values['weight||']);
        self::assertSame($this->ean(1), $values['ean||']);
        self::assertSame((string) $product->getDefaultCategoryId(), $values['category||']);
        self::assertSame((string) $product->getBrandId(), $values['brand||']);
        self::assertSame((string) $product->getTemplateId(), $values['template||']);
        self::assertSame('Bleu|Rouge', $values['feature|Color|'.$this->locale()], 'the titles of the values, sorted, joined by a bar');
    }

    public function testEveryValueAnImportWritesIsWhatTheNextImportFindsStored(): void
    {
        $this->importRow($this->first());
        $written = $this->writtenValues($this->writtenEvents[0]);

        $this->importRow($this->second());
        $stored = $this->storedValues();

        self::assertSame($this->everyFieldButTheTemplate(), $this->keysOf($this->fieldEvents));

        foreach ($stored as $key => $value) {
            self::assertSame($written[$key], $value, $key);
        }

        $written = $this->writtenValues($this->writtenEvents[0]);
        self::assertSame($this->everyFieldButTheTemplate(), $this->keysOf($this->writtenEvents[0]->writtenFields));
        self::assertFalse($this->writtenEvents[0]->productCreated);

        $this->importRow($this->first());

        foreach ($this->storedValues() as $key => $value) {
            self::assertSame($written[$key], $value, $key);
        }

        self::assertSame('<p>Long <i>two</i></p>', $this->storedValues()['description||'.$this->locale()], 'the HTML is compared as it is stored');
    }

    public function testAFieldTheFileDoesNotChangeIsNotAskedAndAnUnchangedRowIsNotAnnounced(): void
    {
        $this->importRow($this->first());

        $job = $this->importRow($this->first());

        self::assertSame(1, $job->getUnchangedRows());
        self::assertSame([], $this->fieldEvents);
        self::assertSame([], $this->writtenEvents);

        $this->importRow($this->first([8 => '11,00']));

        self::assertSame(['price||'], $this->keysOf($this->fieldEvents));
        self::assertSame('10.5', $this->fieldEvents[0]->storedValue);
        self::assertSame('11', $this->fieldEvents[0]->newValue);
        self::assertNotNull($this->fieldEvents[0]->productSaleElementsId);
        self::assertSame(2, $this->fieldEvents[0]->lineNumber);
        self::assertFalse($this->fieldEvents[0]->dryRun);
    }

    public function testASimulationAsksTheListenersButWritesNothingAndAnnouncesNothing(): void
    {
        $this->importRow($this->first());

        $job = $this->importRow($this->second(), dryRun: true);

        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame($this->everyFieldButTheTemplate(), $this->keysOf($this->fieldEvents));
        self::assertTrue($this->fieldEvents[0]->dryRun);
        self::assertSame([], $this->writtenEvents);
        self::assertSame('Mug one', $this->product('EV-1')->getTitle());
        self::assertSame('10.5', rtrim(rtrim((string) $this->priceOf('EV-1'), '0'), '.'));
    }

    public function testACreationIsNotAnnouncedByASimulation(): void
    {
        $job = $this->importRow($this->first(), dryRun: true);

        self::assertSame(1, $job->getCreatedRows());
        self::assertSame([], $this->writtenEvents);
        self::assertSame([], $this->fieldEvents);
    }

    public function testWithoutAListenerTheChangedFieldsAreWrittenAsInTheVersionWithoutEvents(): void
    {
        $this->importRow($this->first());

        $job = $this->importRow($this->second());

        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame('<p>Long <i>two</i></p>', $this->product('EV-1')->getDescription());
        self::assertSame([], $this->reportLines($job, 'warning'));
    }

    public function testARefusedFieldIsKeptWithAWarningAndTheOtherFieldsAreWritten(): void
    {
        $this->importRow($this->first());
        $other = $this->other();
        $this->refusal = static fn (FieldWriteEvent $event): ?string => 'description' === $event->field && $other === $event->locale ? 'edited by hand' : null;

        $job = $this->importRow($this->second());

        self::assertSame(1, $job->getUpdatedRows());
        $stored = ProductI18nQuery::create()->filterById($this->product('EV-1')->getId());
        self::assertSame('<p>Longue un</p>', (clone $stored)->filterByLocale($other)->findOne()->getDescription(), 'the refused field keeps its value');
        self::assertSame('Tasse deux', (clone $stored)->filterByLocale($other)->findOne()->getTitle(), 'the other fields of the same language are written');
        self::assertSame('Mug two', $this->product('EV-1')->getTitle());
        self::assertSame('<p>Long <i>two</i></p>', $this->product('EV-1')->getDescription());

        $warnings = array_map(static fn ($line): string => (string) $line->getMessage(), $this->reportLines($job, 'warning'));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('The field %field was kept: %reason', $warnings[0]);
        self::assertStringContainsString("description ($other)", $warnings[0]);
        self::assertStringContainsString('edited by hand', $warnings[0]);
    }

    private function importThreeRows(bool $second, bool $dryRun = false): \CsvImporter\Model\CsvImporterJob
    {
        $this->fieldEvents = [];
        $this->writtenEvents = [];
        $rows = [];

        foreach ([1, 2, 3] as $number) {
            $rows[] = $this->{$second ? 'second' : 'first'}([0 => 'EV-'.$number, 11 => $this->ean($number + ($second ? 20 : 10))]);
        }

        return $this->importCsv($this->csv([self::HEADER, ...$rows]), ImportMode::CreateOrUpdate, $dryRun, ',', $this->mapping());
    }

    /**
     * @return list<array{key: string, parameters: array<string, string>}>
     */
    private function warningMessages(\CsvImporter\Model\CsvImporterJob $job): array
    {
        return array_map(static function ($line): array {
            $message = \CsvImporter\Report\ReportMessage::fromJson((string) $line->getMessage());

            return ['key' => $message->key, 'parameters' => $message->parameters];
        }, $this->reportLines($job, 'warning'));
    }

    public function testTheFieldsAListenerKeepsQuietlyAreCountedInOneLineOfTheReport(): void
    {
        $this->importThreeRows(false);
        $default = $this->locale();
        $this->keeping = static fn (FieldWriteEvent $event): ?string => \in_array($event->field, ['title', 'chapo'], true) && $default === $event->locale ? 'x' : null;

        $job = $this->importThreeRows(true);

        self::assertSame(3, $job->getUpdatedRows());
        self::assertSame('Mug one', $this->product('EV-1')->getTitle(), 'the kept field keeps its value');
        self::assertSame('<p>Long <i>two</i></p>', $this->product('EV-1')->getDescription(), 'the other fields are written');
        self::assertSame([['key' => '%count fields were kept: %reason', 'parameters' => ['%count' => '6', '%reason' => 'x']]], $this->warningMessages($job));
        self::assertSame(0, \count(array_filter($this->warningMessages($job), static fn (array $message): bool => 'The field %field was kept: %reason' === $message['key'])));
    }

    public function testQuietKeepsAndRefusalsShareTheReportAsASummaryPlusOneWarningPerRefusedField(): void
    {
        $this->importThreeRows(false);
        $default = $this->locale();
        $this->keeping = static fn (FieldWriteEvent $event): ?string => \in_array($event->field, ['title', 'chapo'], true) && $default === $event->locale ? 'x' : null;
        $this->refusal = static fn (FieldWriteEvent $event): ?string => 'meta_title' === $event->field ? 'edited by hand' : null;

        $job = $this->importThreeRows(true);

        $messages = $this->warningMessages($job);
        self::assertCount(4, $messages);
        self::assertCount(1, array_filter($messages, static fn (array $message): bool => '%count fields were kept: %reason' === $message['key'] && '6' === $message['parameters']['%count'] && 'x' === $message['parameters']['%reason']));
        self::assertCount(3, array_filter($messages, static fn (array $message): bool => 'The field %field was kept: %reason' === $message['key'] && 'edited by hand' === $message['parameters']['%reason']));
    }

    public function testASimulationCountsTheQuietKeepsAsTheImportDoes(): void
    {
        $this->importThreeRows(false);
        $default = $this->locale();
        $this->keeping = static fn (FieldWriteEvent $event): ?string => \in_array($event->field, ['title', 'chapo'], true) && $default === $event->locale ? 'x' : null;

        $job = $this->importThreeRows(true, dryRun: true);

        self::assertSame([['key' => '%count fields were kept: %reason', 'parameters' => ['%count' => '6', '%reason' => 'x']]], $this->warningMessages($job));
        self::assertSame('Mug one', $this->product('EV-1')->getTitle());
    }

    public function testEveryFieldAListenerRefusesKeepsItsValueAndTheRowCountsAsUnchanged(): void
    {
        $this->importRow($this->first());
        $this->refusal = static fn (): string => 'frozen';
        $stored = $this->first();
        $product = $this->product('EV-1');
        $category = $product->getDefaultCategoryId();

        $job = $this->importRow($this->second());

        self::assertSame(0, $job->getUpdatedRows());
        self::assertSame(1, $job->getUnchangedRows());
        self::assertSame([], $this->writtenEvents, 'an unchanged row is not announced');
        $product = $this->product('EV-1');
        self::assertSame($stored[1], $product->getTitle());
        self::assertSame($stored[3], $product->getChapo());
        self::assertSame($category, $product->getDefaultCategoryId());
        self::assertSame('10.5', rtrim(rtrim((string) $this->priceOf('EV-1'), '0'), '.'));
        self::assertCount(\count($this->everyFieldButTheTemplate()), $this->reportLines($job, 'warning'));
    }

    public function testRefusingOnlyThePriceLeavesTheRowUpdatedByTheOtherNumbers(): void
    {
        $this->importRow($this->first());
        $this->refusal = static fn (FieldWriteEvent $event): ?string => 'price' === $event->field ? 'agreed price' : null;

        $job = $this->importRow($this->first([8 => '99,00', 9 => '9']));

        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame('10.5', rtrim(rtrim((string) $this->priceOf('EV-1'), '0'), '.'));
        $pse = ProductSaleElementsQuery::create()->filterByProductId($this->product('EV-1')->getId())->findOne();
        self::assertEqualsWithDelta(9.0, $pse->getQuantity(), 0.0001);
        self::assertSame(['stock||'], $this->keysOf($this->writtenEvents[0]->writtenFields), 'the refused price is not announced as written');
    }

    private function combinationMapping(): ImportMapping
    {
        return new ImportMapping([
            'REF' => new ColumnTarget(CatalogField::Reference),
            'PARENT' => new ColumnTarget(CatalogField::ProductReference),
            'TITLE' => new ColumnTarget(CatalogField::Title),
            'LONG' => new ColumnTarget(CatalogField::Description),
            'SIZE' => new ColumnTarget(CatalogField::Attribute, 'Size'),
            'PRICE' => new ColumnTarget(CatalogField::Price),
            'FAMILY' => new ColumnTarget(CatalogField::Category),
        ], null, [], new \CsvImporter\Mapping\Grouping('PARENT'));
    }

    /**
     * @param list<string> $row
     */
    private function importCombination(array $row, bool $dryRun = false): \CsvImporter\Model\CsvImporterJob
    {
        $this->fieldEvents = [];
        $this->writtenEvents = [];

        return $this->importCsv($this->csv([['REF', 'PARENT', 'TITLE', 'LONG', 'SIZE', 'PRICE', 'FAMILY'], $row]), ImportMode::CreateOrUpdate, $dryRun, ',', $this->combinationMapping());
    }

    public function testTheSimulationOfANewCombinationAsksAboutTheFieldsOfTheProductAsTheImportDoes(): void
    {
        $this->importCombination(['CV-1', 'CV', 'Mug', '<p>Long</p>', 'S', '10,00', 'Events Family']);
        $this->refusal = static fn (FieldWriteEvent $event): ?string => 'description' === $event->field ? 'edited by hand' : null;
        $row = ['CV-2', 'CV', 'Mug', '<p>Other long</p>', 'M', '11,00', 'Events Family'];

        $simulation = $this->importCombination($row, dryRun: true);

        self::assertSame(1, $simulation->getCreatedRows());
        self::assertSame(['description||'.$this->locale()], $this->keysOf($this->fieldEvents));
        self::assertTrue($this->fieldEvents[0]->dryRun);
        self::assertNull($this->fieldEvents[0]->productSaleElementsId, 'a field of the product');
        $warnings = array_map(static fn ($line): string => (string) $line->getMessage(), $this->reportLines($simulation, 'warning'));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('description ('.$this->locale().')', $warnings[0]);
        self::assertStringContainsString('edited by hand', $warnings[0]);
        self::assertSame(1, ProductSaleElementsQuery::create()->filterByProductId($this->product('CV')->getId())->count(), 'the simulation writes nothing');
        self::assertSame('<p>Long</p>', $this->product('CV')->getDescription());

        $simulated = $this->keysOf($this->fieldEvents);
        $import = $this->importCombination($row);

        self::assertSame(1, $import->getCreatedRows());
        self::assertSame($simulated, $this->keysOf($this->fieldEvents), 'the import asks the same questions');
        self::assertSame('<p>Long</p>', $this->product('CV')->getDescription());
        self::assertSame(2, ProductSaleElementsQuery::create()->filterByProductId($this->product('CV')->getId())->count());
    }

    private function refuseEverythingThatNamesAReference(): void
    {
        $this->refusal = static fn (FieldWriteEvent $event): ?string => \in_array($event->field, ['category', 'brand', 'template', 'feature'], true) ? 'kept by the guard' : null;
    }

    public function testAFieldThatIsRefusedCreatesNoneOfTheReferencesItsValueNames(): void
    {
        $this->importRow($this->first([14 => '']));
        $this->refuseEverythingThatNamesAReference();

        $job = $this->importRow($this->second());

        $asked = array_filter($this->keysOf($this->fieldEvents), static fn (string $key): bool => 1 === preg_match('/^(brand|category|feature|template)\|/', $key));
        self::assertSame(['brand||', 'category||', 'feature|Color|'.$this->locale(), 'template||'], array_values($asked), 'the listeners are asked, even for references that do not exist yet');
        self::assertSame(0, CategoryI18nQuery::create()->filterByTitle('Kitchen Two')->count());
        self::assertSame(0, CategoryI18nQuery::create()->filterByTitle('Events Two')->count());
        self::assertSame(0, BrandI18nQuery::create()->filterByTitle('Brand Events Two')->count());
        self::assertSame(0, TemplateI18nQuery::create()->filterByName('Template Events')->count());
        self::assertSame(0, FeatureAvI18nQuery::create()->filterByTitle('Vert')->count());
        self::assertSame([], $this->reportLines($job, 'creation'));

        $simulation = $this->importRow($this->second(), dryRun: true);

        self::assertSame([], $this->reportLines($simulation, 'creation'), 'the simulation does not announce them either');

        $this->refusal = null;
        $job = $this->importRow($this->second());

        self::assertSame(1, CategoryI18nQuery::create()->filterByTitle('Kitchen Two')->count(), 'allowed, the same row creates them');
        self::assertSame(1, BrandI18nQuery::create()->filterByTitle('Brand Events Two')->count());
        self::assertSame(1, TemplateI18nQuery::create()->filterByName('Template Events')->count());
        self::assertSame(1, FeatureAvI18nQuery::create()->filterByTitle('Vert')->count());
        self::assertNotEmpty($this->reportLines($job, 'creation'));
    }

    public function testATemplateGivenToAProductThatHasNoneIsPutToTheListeners(): void
    {
        $this->importRow($this->first([14 => '']));
        self::assertNull($this->product('EV-1')->getTemplateId());
        $this->refusal = static fn (FieldWriteEvent $event): ?string => 'template' === $event->field ? 'no template here' : null;

        $job = $this->importRow($this->first());

        self::assertSame(['template||'], $this->keysOf($this->fieldEvents));
        self::assertNull($this->fieldEvents[0]->storedValue);
        self::assertNull($this->fieldEvents[0]->newValue, 'the template does not exist yet, so it has no identifier');
        self::assertSame(1, $job->getUnchangedRows());
        self::assertNull($this->product('EV-1')->getTemplateId(), 'the refused template is not set');
    }
}
