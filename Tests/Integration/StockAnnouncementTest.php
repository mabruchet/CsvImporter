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

use CsvImporter\Import\CatalogImportRunner;
use CsvImporter\Import\StockAnnouncementFlusher;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Thelia\Test\IntegrationTestCase;

/**
 * The stock listeners hear of the lines already committed while the import goes on, not all at the end:
 * a reading of every stock change at once is what a very long file peaks the memory on.
 */
final class StockAnnouncementTest extends IntegrationTestCase
{
    use ImportTestSupport;

    public function testTheAnnouncerIsFlushedEveryProgressStepAndOnceAtTheEnd(): void
    {
        $announcer = $this->countingAnnouncer();

        $this->importWith($announcer, 60);

        self::assertSame(3, $announcer->flushes, 'two steps of 25 lines and the end');
    }

    public function testAShortFileIsFlushedOnceAtTheEnd(): void
    {
        $announcer = $this->countingAnnouncer();

        $this->importWith($announcer, 10);

        self::assertSame(1, $announcer->flushes);
    }

    public function testASimulationFlushesNothing(): void
    {
        $announcer = $this->countingAnnouncer();

        $this->importWith($announcer, 60, true);

        self::assertSame(0, $announcer->flushes);
    }

    public function testTheImportRunsWithoutAnAnnouncer(): void
    {
        $runner = $this->runner(new StockAnnouncementFlusher(new ServiceLocator([])));

        $job = $this->importRows($runner, 30);

        self::assertSame('done', $job->getStatus());
        self::assertSame(30, $job->getCreatedRows());
    }

    public function testTheContainerGivesTheRunnerTheAnnouncerOfTheCore(): void
    {
        $flusher = new \ReflectionProperty(CatalogImportRunner::class, 'stockAnnouncements');
        $services = new \ReflectionProperty(StockAnnouncementFlusher::class, 'services');
        $wired = $services->getValue($flusher->getValue(static::getContainer()->get(CatalogImportRunner::class)));

        self::assertTrue($wired->has(StockAnnouncementFlusher::ANNOUNCER));
        self::assertTrue(method_exists($wired->get(StockAnnouncementFlusher::ANNOUNCER), 'flush'));
    }

    private function countingAnnouncer(): object
    {
        return new class {
            public int $flushes = 0;

            public function flush(): void
            {
                ++$this->flushes;
            }
        };
    }

    private function importWith(object $announcer, int $lines, bool $dryRun = false): void
    {
        $job = $this->importRows($this->runner(new StockAnnouncementFlusher(new ServiceLocator([StockAnnouncementFlusher::ANNOUNCER => static fn (): object => $announcer]))), $lines, $dryRun);

        self::assertSame('done', $job->getStatus());
    }

    private function importRows(CatalogImportRunner $runner, int $lines, bool $dryRun = false): \CsvImporter\Model\CsvImporterJob
    {
        $rows = [['Référence', 'Titre', 'Prix HT', 'Catégorie']];

        for ($line = 1; $line <= $lines; ++$line) {
            $rows[] = ["CSVSA-$line", "Produit $line", '5,00', 'Stock Announcement'];
        }

        $path = sys_get_temp_dir().'/csv-importer-it-'.bin2hex(random_bytes(6)).'.csv';
        file_put_contents($path, $this->csv($rows));
        $this->temporaryFiles[] = $path;

        $mapping = \CsvImporter\Mapping\ImportMapping::fromProposal((new \CsvImporter\Mapping\HeaderGuesser())->guess((new \CsvImporter\Reader\CsvFileReader($path))->headers()));
        $profile = (new \CsvImporter\Profile\ProfileRepository())->save(new \CsvImporter\Profile\ImportProfile(null, 'it-'.bin2hex(random_bytes(6)), null, null, null, $mapping));
        $job = (new \CsvImporter\Job\ImportJobRepository())->create($profile->id, $path, 'file.csv', \CsvImporter\Import\ImportMode::CreateOrUpdate, $dryRun, null);

        $runner->run($job);
        $job->reload();

        return $job;
    }
}
