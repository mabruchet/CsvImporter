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

use CsvImporter\Import\ImportMode;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\HeaderGuesser;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Reader\CsvFileReader;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

/**
 * A catalog file has hundreds of thousands of lines: what the import keeps in memory must not
 * grow with the number of lines it has read. The test suite turns Propel's instance pool off, so
 * the test turns it back on, as it is in production, and checks the import leaves it empty.
 */
final class ImportMemoryTest extends IntegrationTestCase
{
    use ImportTestSupport;

    private const SMALL_BATCH = 150;
    private const LARGE_BATCH = 450;
    private const TOLERATED_EXTRA_BYTES = 1048576;

    public function testWhatTheImportKeepsDoesNotGrowWithTheNumberOfLines(): void
    {
        $poolingWasEnabled = Propel::isInstancePoolingEnabled();
        Propel::enableInstancePooling();

        try {
            $this->import('CSVMEM-W', 20);

            $small = $this->growthOf('CSVMEM-S', self::SMALL_BATCH);
            $large = $this->growthOf('CSVMEM-L', self::LARGE_BATCH);
        } finally {
            $poolingWasEnabled || Propel::disableInstancePooling();
        }

        self::assertLessThan(
            $small + self::TOLERATED_EXTRA_BYTES,
            $large,
            \sprintf('%d lines kept %d bytes, %d lines kept %d bytes: the import holds what it reads', self::SMALL_BATCH, $small, self::LARGE_BATCH, $large),
        );
    }

    private function growthOf(string $prefix, int $lines): int
    {
        $this->forget();
        $before = memory_get_usage();
        $this->import($prefix, $lines);
        $this->forget();

        return memory_get_usage() - $before;
    }

    private function forget(): void
    {
        gc_collect_cycles();
        gc_mem_caches();
    }

    private function import(string $prefix, int $lines): void
    {
        $rows = [['Référence', 'Titre', 'Prix HT', 'Catégorie']];

        for ($line = 1; $line <= $lines; ++$line) {
            $rows[] = ["$prefix-$line", "Produit $prefix $line", '5,00', 'Memory CSV'];
        }

        $path = sys_get_temp_dir().'/csv-importer-it-'.bin2hex(random_bytes(6)).'.csv';
        file_put_contents($path, $this->csv($rows));
        $this->temporaryFiles[] = $path;

        $mapping = ImportMapping::fromProposal((new HeaderGuesser())->guess((new CsvFileReader($path))->headers()));
        $profile = (new ProfileRepository())->save(new ImportProfile(null, 'it-'.bin2hex(random_bytes(6)), null, null, null, $mapping));
        $job = (new ImportJobRepository())->create($profile->id, $path, 'file.csv', ImportMode::CreateOrUpdate, false, null);

        $this->runner()->run($job);
        $job->reload();

        self::assertSame('done', $job->getStatus());
        self::assertSame($lines, $job->getCreatedRows());
    }
}
