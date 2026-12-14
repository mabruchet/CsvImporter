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
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Thelia\Test\IntegrationTestCase;

final class XlsxImportTest extends IntegrationTestCase
{
    use ImportTestSupport;

    public function testItImportsTheSheetTheProfileNamesAndKeepsTheReferencesAsTyped(): void
    {
        $job = $this->importWorkbook([
            'Notes' => [['Référence', 'Désignation', 'Prix HT', 'Famille'], ['NOPE-1', 'Not read', 1, 'Maison XLSX']],
            'Stock' => [['Référence', 'Désignation', 'Prix HT', 'Famille'], ['XLSX-06015162', 'Casque', 72.9, 'Maison XLSX'], ['XLSX-DS393701', 'Gants', 40, 'Maison XLSX']],
        ], 'Stock');

        self::assertSame('done', $job->getStatus());
        self::assertSame(2, $job->getCreatedRows());
        self::assertNull(\Thelia\Model\ProductQuery::create()->findOneByRef('NOPE-1'));
        self::assertSame('Casque', $this->product('XLSX-06015162')?->getTitle());
        self::assertSame('72.9', rtrim(rtrim((string) $this->priceOf('XLSX-06015162'), '0'), '.'));
        self::assertSame('40', rtrim(rtrim((string) $this->priceOf('XLSX-DS393701'), '0'), '.'));
    }

    public function testANumberTypedInACellIsImportedWithTheDecimalSeparatorOfTheProfile(): void
    {
        $job = $this->importWorkbook(['Stock' => [['Référence', 'Désignation', 'Prix HT', 'Famille'], ['XLSX-COMMA', 'Comma', 40.5, 'Maison XLSX'], ['XLSX-SMALL', 'Small', 0.125, 'Maison XLSX']]], 'Stock', ',');

        self::assertSame('done', $job->getStatus());
        self::assertSame(2, $job->getCreatedRows());
        self::assertSame('40.5', rtrim(rtrim((string) $this->priceOf('XLSX-COMMA'), '0'), '.'));
        self::assertSame('0.125', rtrim((string) $this->priceOf('XLSX-SMALL'), '0'));
    }

    public function testANumberTypedInACellIsNeverAmbiguousWhenTheProfileHasNoSeparator(): void
    {
        $job = $this->importWorkbook(['Stock' => [['Référence', 'Désignation', 'Prix HT', 'Famille'], ['XLSX-THREE', 'Three', 12.345, 'Maison XLSX'], ['XLSX-HALF', 'Half', 40.5, 'Maison XLSX']]], 'Stock');

        self::assertSame('done', $job->getStatus());
        self::assertSame(2, $job->getCreatedRows());
        self::assertSame('12.345', rtrim((string) $this->priceOf('XLSX-THREE'), '0'));
        self::assertSame('40.5', rtrim(rtrim((string) $this->priceOf('XLSX-HALF'), '0'), '.'));
    }

    public function testATextCellWithACommaIsStillReadWhenTheProfileHasNoSeparator(): void
    {
        $job = $this->importWorkbook(['Stock' => [['Référence', 'Désignation', 'Prix HT', 'Famille'], ['XLSX-TEXT', 'Text', '12,5', 'Maison XLSX']]], 'Stock');

        self::assertSame('done', $job->getStatus());
        self::assertSame('12.5', rtrim(rtrim((string) $this->priceOf('XLSX-TEXT'), '0'), '.'));
    }

    public function testItReadsTheFirstSheetWhenTheProfileNamesNone(): void
    {
        $job = $this->importWorkbook([
            'Notes' => [['Référence', 'Désignation', 'Prix HT', 'Famille'], ['XLSX-FIRST', 'First sheet', 5, 'Maison XLSX']],
            'Stock' => [['Référence', 'Désignation', 'Prix HT', 'Famille'], ['XLSX-SECOND', 'Second sheet', 6, 'Maison XLSX']],
        ], null);

        self::assertSame('done', $job->getStatus());
        self::assertNotNull($this->product('XLSX-FIRST'));
        self::assertNull($this->product('XLSX-SECOND'));
    }

    public function testASheetThatIsNotInTheWorkbookFailsTheJobWithAReadableReason(): void
    {
        $job = $this->importWorkbook(['Stock' => [['Référence', 'Désignation', 'Prix HT', 'Famille'], ['XLSX-LOST', 'Lost', 5, 'Maison XLSX']]], 'Prix');

        self::assertSame('failed', $job->getStatus());
        self::assertStringContainsString('is not in the workbook', (string) $job->getError());
        self::assertNull($this->product('XLSX-LOST'));
    }

    /**
     * @param array<string, list<list<mixed>>> $sheets
     */
    private function importWorkbook(array $sheets, ?string $sheet, ?string $decimalSeparator = null): CsvImporterJob
    {
        $path = sys_get_temp_dir().'/csv-importer-it-'.bin2hex(random_bytes(6)).'.xlsx';
        $this->temporaryFiles[] = $path;
        $writer = new Writer();
        $writer->openToFile($path);
        $first = true;

        foreach ($sheets as $name => $lines) {
            $writer->{$first ? 'getCurrentSheet' : 'addNewSheetAndMakeItCurrent'}()->setName((string) $name);
            $first = false;

            foreach ($lines as $line) {
                $writer->addRow(Row::fromValues($line));
            }
        }

        $writer->close();

        $mapping = new ImportMapping([
            'Référence' => new ColumnTarget(CatalogField::Reference),
            'Désignation' => new ColumnTarget(CatalogField::Title),
            'Prix HT' => new ColumnTarget(CatalogField::Price),
            'Famille' => new ColumnTarget(CatalogField::Category),
        ], $sheet);
        $profile = (new ProfileRepository())->save(new ImportProfile(null, 'it-'.bin2hex(random_bytes(6)), null, null, $decimalSeparator, $mapping));
        $job = (new ImportJobRepository())->create($profile->id, $path, 'stock.xlsx', ImportMode::CreateOrUpdate, false, null);

        $this->runner()->run($job);
        $job->reload();

        return $job;
    }
}
