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

namespace CsvImporter\Tests\Unit\Reader;

use CsvImporter\Reader\CsvFileReader;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Reader\SourceRow;
use CsvImporter\Reader\UnreadableFileException;
use CsvImporter\Reader\XlsxFileReader;
use PHPUnit\Framework\TestCase;

final class ReaderFactoryTest extends TestCase
{
    use XlsxFixtureTrait;

    public function testAnXlsxFileGetsTheSpreadsheetReaderOnTheSheetTheProfileNames(): void
    {
        $path = $this->workbook(['Notes' => [['x'], ['nope']], 'Stock' => [['ref'], ['A1']]]);

        $reader = (new ReaderFactory())->open($path, null, null, 'Stock');

        self::assertInstanceOf(XlsxFileReader::class, $reader);
        self::assertSame(['ref'], $reader->headers());
    }

    public function testAWorkbookIsRefusedInPlainWordsWhenTheSpreadsheetLibraryIsNotInstalled(): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('composer require openspout/openspout');

        (new ReaderFactory('CsvImporter\\Tests\\AbsentLibrary'))->open($path, null, null, null);
    }

    public function testTheFactoryRefusesAWorkbookWhoseFormulaHasNoResult(): void
    {
        $path = $this->workbook(['Stock' => [['prix', 'net'], [40, '=A2*1.8']]]);

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The cell %cell holds a formula without a result: open the workbook in a spreadsheet program and save it again');

        (new ReaderFactory())->open($path, null, null, null);
    }

    public function testTheFactoryReadsAFormulaTheWorkbookHoldsAResultFor(): void
    {
        $path = $this->workbook(['Stock' => [['prix', 'net'], [40, '=A2*1.8']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<f>A2*1.8</f>', '<f>A2*1.8</f><v>42</v>', $xml));

        $rows = iterator_to_array((new ReaderFactory())->open($path, null, null, null)->rows(), false);

        self::assertSame('42', $rows[0]->cells['net']);
    }

    public function testTheDecimalSeparatorOfTheProfileReachesTheSpreadsheetReaderAndLeavesACsvAlone(): void
    {
        $workbook = $this->workbook(['Stock' => [['ref', 'prix'], ['A1', 40.5]]]);

        self::assertSame('40,5', iterator_to_array((new ReaderFactory())->open($workbook, null, null, null, ',')->rows(), false)[0]->cells['prix']);
        self::assertSame('40.5', iterator_to_array((new ReaderFactory())->open($workbook, null, null, null)->rows(), false)[0]->cells['prix']);
        self::assertSame('40.5', iterator_to_array((new ReaderFactory())->open($this->file("ref;prix\nA1;40.5\n"), null, null, null, ',')->rows(), false)[0]->cells['prix']);
    }

    public function testAnXlsxFileReadsTheFirstSheetWhenTheProfileNamesNone(): void
    {
        $path = $this->workbook(['Notes' => [['x'], ['nope']], 'Stock' => [['ref'], ['A1']]]);

        self::assertSame(['x'], (new ReaderFactory())->open($path, null, null, null)->headers());
    }

    public function testACsvFileGetsTheCsvReaderWithTheDialectOfTheProfileCompletedByTheFile(): void
    {
        $reader = (new ReaderFactory())->open($this->file("ref|titre\nA1|Chaise\n"), '|', null, 'ignored for a csv');

        self::assertInstanceOf(CsvFileReader::class, $reader);
        self::assertSame(['ref', 'titre'], $reader->headers());
        self::assertEquals([new SourceRow(2, ['ref' => 'A1', 'titre' => 'Chaise'])], iterator_to_array($reader->rows(), false));
    }

    public function testTheSameReferencesComeBackIntactFromACsvAndFromAnXlsx(): void
    {
        $factory = new ReaderFactory();
        $csv = $factory->open($this->file("ref;titre\n06015162;Casque\nDS393701;Gants\n"), null, null, null);
        $xlsx = $factory->open($this->workbook(['Stock' => [['ref', 'titre'], ['06015162', 'Casque'], ['DS393701', 'Gants']]]), null, null, null);

        self::assertSame(['06015162', 'DS393701'], array_map(static fn (SourceRow $row): string => $row->cells['ref'], iterator_to_array($csv->rows(), false)));
        self::assertEquals(iterator_to_array($csv->rows(), false), iterator_to_array($xlsx->rows(), false));
    }

    public function testATextFileRenamedXlsxIsRefusedWithAReadableMessage(): void
    {
        $path = $this->directory().'/renamed.xlsx';
        file_put_contents($path, "ref;titre\nA1;Chaise\n");

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The file is not a valid Excel workbook: save it again as .xlsx');

        (new ReaderFactory())->open($path, null, null, null);
    }

    public function testAWorkbookRenamedCsvIsNotTakenForTextEither(): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);
        $renamed = $this->directory().'/renamed.csv';
        copy($path, $renamed);

        $this->expectException(UnreadableFileException::class);

        (new ReaderFactory())->open($renamed, null, null, null);
    }

    public function testTheExtensionIsReadWhateverItsCase(): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);
        $upper = $this->directory().'/UPPER.XLSX';
        copy($path, $upper);

        self::assertInstanceOf(XlsxFileReader::class, (new ReaderFactory())->open($upper, null, null, null));
    }

    public function testAMissingFileIsRefused(): void
    {
        $this->expectException(UnreadableFileException::class);

        (new ReaderFactory())->open($this->directory().'/missing.xlsx', null, null, null);
    }
}
