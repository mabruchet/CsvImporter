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

use CsvImporter\Event\RowWrittenEvent;
use CsvImporter\Model\CsvImporterJobQuery;
use CsvImporter\Model\CsvImporterProfileQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\BrandI18nQuery;
use Thelia\Model\BrandQuery;
use Thelia\Model\CategoryI18nQuery;
use Thelia\Model\CategoryQuery;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A listener that hears of a written row is part of the row: when it fails, the row is taken back.
 * The test commits for real, so it cleans up what it writes.
 */
final class RowWrittenRollbackTest extends IntegrationTestCase
{
    use ImportTestSupport;

    protected bool $useTransaction = false;

    private ?string $failOn = null;
    private ?\Closure $listener = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->listener = function (RowWrittenEvent $event): void {
            if (null !== $this->failOn && $this->failOn === ($event->cells['Référence'] ?? null)) {
                throw new \RuntimeException('the listener broke');
            }
        };
        static::getContainer()->get('event_dispatcher')->addListener(RowWrittenEvent::class, $this->listener, -1000);
    }

    protected function tearDown(): void
    {
        static::getContainer()->get('event_dispatcher')->removeListener(RowWrittenEvent::class, $this->listener);

        foreach (ProductQuery::create()->filterByRef('CSVWR-%')->find() as $product) {
            static::getContainer()->get(ProductFacade::class)->delete($product->getId());
        }

        foreach (CategoryQuery::create()->useCategoryI18nQuery()->filterByTitle('Written %', Criteria::LIKE)->endUse()->orderById('desc')->find() as $category) {
            $category->delete();
        }

        foreach (BrandQuery::create()->useBrandI18nQuery()->filterByTitle('Written %', Criteria::LIKE)->endUse()->find() as $brand) {
            $brand->delete();
        }

        CsvImporterJobQuery::create()->filterBySourceName('file.csv')->delete();
        CsvImporterProfileQuery::create()->filterByName('it-%', Criteria::LIKE)->delete();

        parent::tearDown();
    }

    private function rows(string $title = 'Premier', string $price = '10'): string
    {
        return $this->csv([
            ['Référence', 'Désignation', 'Prix HT', 'Famille', 'Marque'],
            ['CSVWR-1', $title, $price, 'Written A > Written B', 'Written Marque'],
            ['CSVWR-2', 'Second', '20', 'Written A > Written B', 'Written Marque'],
        ]);
    }

    public function testAListenerThatFailsOnARowTakesItsCreationBackAndTheOtherRowsGoOn(): void
    {
        $this->failOn = 'CSVWR-1';
        $failing = $this->importCsv($this->rows());

        self::assertSame('done', $failing->getStatus());
        self::assertSame(1, $failing->getCreatedRows());
        self::assertSame(1, $failing->getFailedRows());
        self::assertNull($this->product('CSVWR-1'), 'the product is not created');
        self::assertNotNull($this->product('CSVWR-2'));
        $failed = array_map(static fn ($line): string => (string) $line->getMessage(), $this->reportLines($failing, 'failed'));
        self::assertCount(1, $failed);
        self::assertStringContainsString('the listener broke', $failed[0]);

        $this->failOn = null;
        $again = $this->importCsv($this->rows());

        self::assertSame(1, $again->getCreatedRows(), 'the row that failed is created by the next import');
        self::assertSame(1, $again->getUnchangedRows());
        self::assertSame(1, CategoryI18nQuery::create()->filterByTitle('Written B')->count());
        self::assertSame(1, BrandI18nQuery::create()->filterByTitle('Written Marque')->count());
    }

    public function testAListenerThatFailsOnAnUpdateLeavesTheProductAsItWas(): void
    {
        $this->importCsv($this->rows());
        $this->failOn = 'CSVWR-1';

        $job = $this->importCsv($this->rows('Premier modifié', '15'));

        self::assertSame(1, $job->getFailedRows());
        self::assertSame(0, $job->getUpdatedRows());
        self::assertSame('Premier', $this->product('CSVWR-1')->getTitle());
        self::assertSame('10', rtrim(rtrim((string) $this->priceOf('CSVWR-1'), '0'), '.'));
    }
}
