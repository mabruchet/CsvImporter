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

use CsvImporter\Reader\SourceRow;
use CsvImporter\Reader\UnreadableFileException;
use CsvImporter\Reader\XlsxFileReader;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class XlsxFileReaderTest extends TestCase
{
    use XlsxFixtureTrait;

    public function testItReadsTheRowsByHeaderWithTheirLineNumber(): void
    {
        $reader = new XlsxFileReader($this->workbook(['Stock' => [['ref', 'titre', 'prix'], ['A1', 'Chaise', 10], ['A2', 'Table', 20]]]));

        self::assertSame(['ref', 'titre', 'prix'], $reader->headers());
        self::assertEquals([
            new SourceRow(2, ['ref' => 'A1', 'titre' => 'Chaise', 'prix' => '10']),
            new SourceRow(3, ['ref' => 'A2', 'titre' => 'Table', 'prix' => '20']),
        ], iterator_to_array($reader->rows(), false));
    }

    #[DataProvider('sharedStringsOrInline')]
    public function testAReferenceTypedAsTextKeepsItsLeadingZeroAndItsLetters(bool $sharedStrings): void
    {
        $reader = new XlsxFileReader($this->workbook(['Stock' => [['ref', 'titre'], ['06015162', 'Casque'], ['DS393701', 'Gants'], ['00012', 'Sac']]], [], $sharedStrings));

        self::assertSame(['06015162', 'DS393701', '00012'], array_map(static fn (SourceRow $row): string => $row->cells['ref'], iterator_to_array($reader->rows(), false)));
    }

    public static function sharedStringsOrInline(): iterable
    {
        yield 'inline strings' => [false];
        yield 'shared strings' => [true];
    }

    public function testNumbersComeBackWithoutScientificNotationNorLoss(): void
    {
        $values = [40, 72.9, 6015162, 0.1 + 0.2, 1.5E-7, 1.0E+20, -3.25, 0, 1234567.891, 12.0];
        $reader = new XlsxFileReader($this->workbook(['Stock' => [['valeur'], ...array_map(static fn (int|float $value): array => [$value], $values)]]));

        self::assertSame(['40', '72.9', '6015162', '0.3', '0.00000015', '100000000000000000000', '-3.25', '0', '1234567.891', '12'], array_map(static fn (SourceRow $row): string => $row->cells['valeur'], iterator_to_array($reader->rows(), false)));
    }

    public function testANumberTypedInACellIsHandedOverWithTheDecimalSeparatorOfTheImport(): void
    {
        $path = $this->workbook(['Stock' => [['a', 'b', 'c', 'd', 'e'], [0.125, 12.345, 40.5, 1234, '40.5']]]);

        self::assertSame(['a' => '0,125', 'b' => '12,345', 'c' => '40,5', 'd' => '1234', 'e' => '40.5'], iterator_to_array((new XlsxFileReader($path, null, XlsxFileReader::MAX_UNCOMPRESSED_BYTES, ','))->rows(), false)[0]->cells, 'a text cell stays as typed');
        self::assertSame(['a' => '0.125', 'b' => '12.345', 'c' => '40.5', 'd' => '1234', 'e' => '40.5'], iterator_to_array((new XlsxFileReader($path, null, XlsxFileReader::MAX_UNCOMPRESSED_BYTES, '.'))->rows(), false)[0]->cells);
        self::assertSame(['a' => '0.125', 'b' => '12.345', 'c' => '40.5', 'd' => '1234', 'e' => '40.5'], iterator_to_array((new XlsxFileReader($path))->rows(), false)[0]->cells);
    }

    public function testANumberInACellWithAZerosFormatIsPaddedToTheWidthOfTheFormat(): void
    {
        $reader = new XlsxFileReader($this->formattedWorkbook([
            ['ref', 'code', 'price', 'plain', 'text', 'long'],
            [[6015162, '00000000'], [123, '000000'], [7, '0.00'], 5, ['6015162', '00000000'], [123456789, '00000000']],
        ]));

        self::assertSame(['ref' => '06015162', 'code' => '000123', 'price' => '7', 'plain' => '5', 'text' => '6015162', 'long' => '123456789'], iterator_to_array($reader->rows(), false)[0]->cells);
    }

    public function testAZerosFormatPadsTheLinesItIsOnAndOnlyThose(): void
    {
        $reader = new XlsxFileReader($this->formattedWorkbook([
            ['ref', 'other'],
            [[6015162, '00000000'], 12],
            [6015162, [12, '00000000']],
        ]));

        self::assertSame([['ref' => '06015162', 'other' => '12'], ['ref' => '6015162', 'other' => '00000012']], array_map(static fn (SourceRow $row): array => $row->cells, iterator_to_array($reader->rows(), false)));
    }

    public function testAFormulaWhoseResultIsAnEmptyTextIsAResult(): void
    {
        foreach (['<v></v>', '<v/>'] as $value) {
            $path = $this->workbook(['Stock' => [['prix', 'net'], [40, '=A2*1.8']]]);
            $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<c r="B2" s="0"><f>A2*1.8</f></c>', '<c r="B2" s="0" t="str"><f>A2*1.8</f>'.$value.'</c>', $xml));

            $rows = iterator_to_array((new XlsxFileReader($path))->rows(), false);

            self::assertSame(['prix' => '40', 'net' => ''], $rows[0]->cells, $value);
        }
    }

    public function testAFormulaOfTheTextTypeWithoutAnyValueStillHasNoResult(): void
    {
        $path = $this->workbook(['Stock' => [['prix', 'net'], [40, '=A2*1.8']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<c r="B2" s="0"><f>A2*1.8</f></c>', '<c r="B2" s="0" t="str"><f>A2*1.8</f></c>', $xml));

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The cell %cell holds a formula without a result');

        new XlsxFileReader($path);
    }

    public function testAFormulaWithAnEmptyValueOnANumberStillHasNoResult(): void
    {
        $path = $this->workbook(['Stock' => [['prix', 'net'], [40, '=A2*1.8']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<c r="B2" s="0"><f>A2*1.8</f></c>', '<c r="B2" s="0" t="n"><f>A2*1.8</f><v/></c>', $xml));

        $this->expectException(UnreadableFileException::class);

        new XlsxFileReader($path);
    }

    public function testADeclarationFarBeyondTheFirstBytesOfAPartIsStillRefused(): void
    {
        $path = $this->workbook(['Stock' => [['ref', 'titre'], ['A1', 'Chaise']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>', '<?xml version="1.0" encoding="UTF-8"?><!--'.str_repeat('x', 20000).'--><!DOCTYPE worksheet [<!ENTITY a "b">]>', $xml));

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The workbook declares XML entities, which a spreadsheet never does');

        new XlsxFileReader($path);
    }

    public function testAPartThatUnpacksToMoreThanItsDirectoryEntryDeclaresIsRefused(): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);
        $zip = new \ZipArchive();
        $zip->open($path);
        $zip->addFromString('xl/padding.bin', str_repeat("\0", 300000));
        $zip->close();
        $this->declareSize($path, 'xl/padding.bin', 1000);

        self::assertSame(1000, $this->declaredSize($path, 'xl/padding.bin'), 'the fixture lies about its size, and stays under the limit by what it declares');

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The file is not a valid Excel workbook: save it again as .xlsx');

        new XlsxFileReader($path, null, 100000);
    }

    public function testTheNoiseOfBinaryFloatsPastTheFifteenthDigitIsDropped(): void
    {
        $path = $this->workbook(['Stock' => [['valeur'], [111], [222], [333]]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace(['<v>111</v>', '<v>222</v>', '<v>333</v>'], ['<v>72.900000000000006</v>', '<v>0.30000000000000004</v>', '<v>1234567.8910000001</v>'], $xml));

        self::assertSame(['72.9', '0.3', '1234567.891'], array_map(static fn (SourceRow $row): string => $row->cells['valeur'], iterator_to_array((new XlsxFileReader($path))->rows(), false)));
    }

    public function testADateComesBackInIsoFormAndATimeOfDayKeepsItsTime(): void
    {
        $reader = new XlsxFileReader($this->workbook(['Stock' => [['date'], [new \DateTimeImmutable('2026-12-14')], [new \DateTimeImmutable('2026-12-14 09:30:15')]]]));

        self::assertSame(['2026-12-14', '2026-12-14 09:30:15'], array_map(static fn (SourceRow $row): string => $row->cells['date'], iterator_to_array($reader->rows(), false)));
    }

    public function testABooleanComesBackAsOneOrZero(): void
    {
        $reader = new XlsxFileReader($this->workbook(['Stock' => [['actif'], [true], [false]]]));

        self::assertSame(['1', '0'], array_map(static fn (SourceRow $row): string => $row->cells['actif'], iterator_to_array($reader->rows(), false)));
    }

    public function testAFormulaGivesTheValueTheFileStoredForIt(): void
    {
        $path = $this->workbook(['Stock' => [['prix', 'net'], [40, '=A2*1.8']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<f>A2*1.8</f>', '<f>A2*1.8</f><v>72</v>', $xml));

        $rows = iterator_to_array((new XlsxFileReader($path))->rows(), false);

        self::assertSame('72', $rows[0]->cells['net']);
    }

    public function testAFormulaWithoutAResultIsRefusedAndTheFirstCellIsNamed(): void
    {
        $path = $this->workbook(['Stock' => [['prix', 'net'], [40, 'a'], [50, '=A3*1.8'], [60, '=A4*1.8']]]);

        try {
            new XlsxFileReader($path);
            self::fail('The formula has no result');
        } catch (UnreadableFileException $unreadable) {
            self::assertSame('The cell %cell holds a formula without a result: open the workbook in a spreadsheet program and save it again', $unreadable->getMessage());
            self::assertSame(['%cell' => 'B3'], $unreadable->parameters);
        }
    }

    public function testAFormulaWithAnEmptyResultCountsAsWithoutOne(): void
    {
        $path = $this->workbook(['Stock' => [['prix', 'net'], [40, '=A2*1.8']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<f>A2*1.8</f>', '<f>A2*1.8</f><v></v>', $xml));

        $this->expectException(UnreadableFileException::class);

        new XlsxFileReader($path);
    }

    public function testAFormulaWithoutAResultOnTheSheetTheImportReadsIsRefusedWhateverTheOtherSheetsHold(): void
    {
        $path = $this->workbook(['Notes' => [['x'], ['=1+1']], 'Stock' => [['ref'], ['A1']]]);

        self::assertSame(['ref'], (new XlsxFileReader($path, 'Stock'))->headers());

        $this->expectException(UnreadableFileException::class);

        new XlsxFileReader($path, 'Notes');
    }

    public function testASharedFormulaWithoutAResultIsRefusedToo(): void
    {
        $path = $this->workbook(['Stock' => [['prix', 'net'], [40, '=A2*1.8']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<f>A2*1.8</f>', '<f t="shared" si="0"/>', $xml));

        $this->expectException(UnreadableFileException::class);

        new XlsxFileReader($path);
    }

    public function testTheSheetIsChosenByItsName(): void
    {
        $path = $this->workbook(['Notes' => [['x'], ['nope']], 'Stock' => [['ref'], ['A1']], 'Prix' => [['ref'], ['B2']]]);

        self::assertSame(['x'], (new XlsxFileReader($path))->headers());
        self::assertSame(['ref'], (new XlsxFileReader($path, 'Stock'))->headers());
        self::assertSame('B2', iterator_to_array((new XlsxFileReader($path, 'Prix'))->rows(), false)[0]->cells['ref']);
        self::assertSame(['ref'], (new XlsxFileReader($path, ' stock '))->headers());
    }

    public function testASheetThatIsNotInTheWorkbookIsRefusedAndTheSheetsAreListed(): void
    {
        $path = $this->workbook(['Notes' => [['x']], 'Stock' => [['ref']]]);

        try {
            new XlsxFileReader($path, 'Prix');
            self::fail('The sheet does not exist');
        } catch (UnreadableFileException $unreadable) {
            self::assertSame('The sheet "%sheet" is not in the workbook, which holds: %sheets', $unreadable->getMessage());
            self::assertSame(['%sheet' => 'Prix', '%sheets' => '"Notes", "Stock"'], $unreadable->parameters);
        }
    }

    public function testBlankLinesAreSkippedAndTheLineNumbersStayThoseOfTheSpreadsheet(): void
    {
        $reader = new XlsxFileReader($this->workbook(['Stock' => [[], ['ref', 'titre'], ['A1', 'Chaise'], [], [null, ' '], ['A2', 'Table']]]));

        self::assertSame(['ref', 'titre'], $reader->headers());
        self::assertEquals([
            new SourceRow(3, ['ref' => 'A1', 'titre' => 'Chaise']),
            new SourceRow(6, ['ref' => 'A2', 'titre' => 'Table']),
        ], iterator_to_array($reader->rows(), false));
    }

    public function testTheCellsAreTrimmedAndAnUnnamedColumnIsIgnored(): void
    {
        $reader = new XlsxFileReader($this->workbook(['Stock' => [[' ref ', '', 'titre'], [' A1 ', 'ignored', ' Chaise ']]]));

        self::assertSame(['ref', 'titre'], $reader->headers());
        self::assertSame(['ref' => 'A1', 'titre' => 'Chaise'], iterator_to_array($reader->rows(), false)[0]->cells);
    }

    public function testALineWiderThanTheHeaderIsFlaggedAndAShorterOneIsRead(): void
    {
        $reader = new XlsxFileReader($this->workbook(['Stock' => [['ref', 'titre'], ['A1', 'Chaise', 'extra'], ['A2'], ['A3', 'Table']]]));

        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame('Expected %expected cells, found %found', $rows[0]->problem);
        self::assertSame(['%expected' => 2, '%found' => 3], $rows[0]->problemParameters);
        self::assertSame(['ref' => 'A2', 'titre' => ''], $rows[1]->cells);
        self::assertNull($rows[2]->problem);
    }

    public function testAMergedRangeRepeatsItsTopLeftValueOnEveryLineAndColumnItCovers(): void
    {
        $path = $this->workbook(
            ['Stock' => [['famille', 'ref', 'taille', 'prix'], ['Casques', 'A1', 'M', 10], [null, 'A2', 'L', 20], [null, 'A3', null, 30], ['Gants', 'A4', 'S', 40]]],
            [[0, 2, 0, 4], [2, 4, 3, 4]],
        );

        $rows = iterator_to_array((new XlsxFileReader($path))->rows(), false);

        self::assertSame(['Casques', 'Casques', 'Casques', 'Gants'], array_map(static fn (SourceRow $row): string => $row->cells['famille'], $rows));
        self::assertSame(['10', '20', '30', '40'], array_map(static fn (SourceRow $row): string => $row->cells['prix'], $rows));
        self::assertSame('', $rows[2]->cells['taille'] === '' ? '' : 'merged range must not fill the line outside of it');
    }

    public function testAMergedRangeAcrossColumnsFillsTheNeighbours(): void
    {
        $path = $this->workbook(['Stock' => [['a', 'b', 'c'], ['X', null, null]]], [[0, 2, 2, 2]]);

        self::assertSame(['a' => 'X', 'b' => 'X', 'c' => 'X'], iterator_to_array((new XlsxFileReader($path))->rows(), false)[0]->cells);
    }

    public function testASpreadsheetErrorFlagsTheLineInsteadOfPassingAsEmpty(): void
    {
        $path = $this->directory().'/errors.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['ref', 'prix']));
        $writer->addRow(new Row([Cell::fromValue('A1'), new ErrorCell('#N/A', null)]));
        $writer->addRow(Row::fromValues(['A2', 5]));
        $writer->close();

        $rows = iterator_to_array((new XlsxFileReader($path))->rows(), false);

        self::assertSame('The cell of the column "%column" holds a spreadsheet error', $rows[0]->problem);
        self::assertSame(['%column' => 'prix'], $rows[0]->problemParameters);
        self::assertNull($rows[1]->problem);
    }

    public function testAWorkbookWithoutAnyLineIsRefused(): void
    {
        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The file is empty');

        new XlsxFileReader($this->workbook(['Stock' => []]));
    }

    public function testAHeaderWithoutAnyNameIsRefused(): void
    {
        $path = $this->directory().'/nameless.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(new Row([new ErrorCell('#REF!', null)]));
        $writer->close();

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The first line of the file has no column name');

        new XlsxFileReader($path);
    }

    public function testTwoColumnsWithTheSameNameAreRefused(): void
    {
        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The column "%column" appears twice in the first line');

        new XlsxFileReader($this->workbook(['Stock' => [['ref', 'ref']]]));
    }

    public function testAFileThatIsNotAZipIsRefused(): void
    {
        $path = $this->directory().'/fake.xlsx';
        file_put_contents($path, "ref;titre\nA1;Chaise\n");

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The file is not a valid Excel workbook: save it again as .xlsx');

        new XlsxFileReader($path);
    }

    public function testAZipThatIsNotAWorkbookIsRefusedInsteadOfCrashing(): void
    {
        $path = $this->directory().'/other.xlsx';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('readme.txt', 'hello');
        $zip->close();

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The workbook cannot be read: check that it is a valid .xlsx file');

        new XlsxFileReader($path);
    }

    public function testAWorkbookThatUnpacksBeyondTheLimitIsRefusedBeforeAnythingIsRead(): void
    {
        $lines = [['ref', 'titre']];

        for ($index = 0; $index < 3000; ++$index) {
            $lines[] = ['R'.$index, 'Titre numero '.$index];
        }

        $path = $this->workbook(['Stock' => $lines]);

        try {
            new XlsxFileReader($path, null, 100000);
            self::fail('The workbook unpacks to more than the limit');
        } catch (UnreadableFileException $unreadable) {
            self::assertSame('The workbook is larger than %limit MB once unpacked', $unreadable->getMessage());
        }

        self::assertSame(['ref', 'titre'], (new XlsxFileReader($path))->headers());
    }

    public function testAnEntryThatCompressesFarMoreThanASpreadsheetDoesIsRefused(): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);
        $zip = new \ZipArchive();
        $zip->open($path);
        $zip->addFromString('xl/padding.bin', str_repeat("\0", 3 * 1048576));
        $zip->close();

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The workbook is compressed far more than a spreadsheet ever is');

        new XlsxFileReader($path);
    }

    public function testAWorkbookWithTooManyFilesIsRefused(): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);
        $zip = new \ZipArchive();
        $zip->open($path);

        for ($index = 0; $index <= XlsxFileReader::MAX_ENTRIES; ++$index) {
            $zip->addFromString('xl/media/'.$index.'.txt', 'x');
        }

        $zip->close();

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The workbook holds too many files');

        new XlsxFileReader($path);
    }

    public function testAnExternalEntityIsNeverResolvedNorAccepted(): void
    {
        $secret = $this->directory().'/secret.txt';
        file_put_contents($secret, 'TOP-SECRET-CONTENT');
        $path = $this->workbook(['Stock' => [['ref', 'titre'], ['A1', 'MARKER']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>', '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE worksheet [<!ENTITY xxe SYSTEM "file://'.$secret.'">]>', str_replace('MARKER', '&xxe;', $xml)));

        try {
            new XlsxFileReader($path);
            self::fail('The declaration of an entity is refused');
        } catch (UnreadableFileException $unreadable) {
            self::assertSame('The workbook declares XML entities, which a spreadsheet never does', $unreadable->getMessage());
        }

        $zip = new \ZipArchive();
        $zip->open($path);
        $control = new \DOMDocument();
        $control->loadXML((string) $zip->getFromName('xl/worksheets/sheet1.xml'), \LIBXML_NOENT | \LIBXML_DTDLOAD);
        $zip->close();

        self::assertStringContainsString('TOP-SECRET-CONTENT', (string) $control->documentElement?->textContent, 'the fixture is a working entity attack when the parser is told to resolve entities');
        self::assertStringNotContainsString('TOP-SECRET-CONTENT', $this->readWithoutOurChecks($path));
    }

    public function testAnEntityExplosionStaysSmallWhenTheLibraryIsLeftAlone(): void
    {
        $path = $this->workbook(['Stock' => [['ref', 'titre'], ['A1', 'MARKER']]]);
        $declarations = '<!ENTITY a0 "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa">';

        for ($level = 1; $level <= 9; ++$level) {
            $declarations .= '<!ENTITY a'.$level.' "'.str_repeat('&a'.($level - 1).';', 10).'">';
        }

        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>', '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE worksheet ['.$declarations.']>', str_replace('MARKER', '&a9;', $xml)));

        $before = memory_get_peak_usage(true);

        set_error_handler(static fn (): bool => true);

        try {
            $read = $this->readWithoutOurChecks($path);
        } catch (\Throwable) {
            $read = '';
        } finally {
            restore_error_handler();
        }

        self::assertLessThan(32 * 1048576, memory_get_peak_usage(true) - $before);
        self::assertLessThan(10000, \strlen($read));
    }

    public function testACellFarBeyondTheSizeOfASpreadsheetCellIsRefused(): void
    {
        $path = $this->workbook(['Stock' => [['ref', 'titre'], ['A1', 'MARKERLONG']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('MARKERLONG', substr(base64_encode(random_bytes(1000000)), 0, 1200000), $xml));

        try {
            iterator_to_array((new XlsxFileReader($path))->rows(), false);
            self::fail('The cell is too long');
        } catch (UnreadableFileException $unreadable) {
            self::assertSame('The line %line holds a cell that is far too long', $unreadable->getMessage());
            self::assertSame(['%line' => 2], $unreadable->parameters);
        }
    }

    public function testTheTemporaryFilesOfTheLibraryAreGoneOnceTheRowsAreRead(): void
    {
        $lines = [['ref']];

        for ($index = 0; $index < 30; ++$index) {
            $lines[] = ['R'.$index];
        }

        $before = glob(sys_get_temp_dir().'/*') ?: [];
        iterator_to_array((new XlsxFileReader($this->workbook(['Stock' => $lines], [], true)))->rows(), false);

        self::assertSame([], array_values(array_diff(glob(sys_get_temp_dir().'/*') ?: [], $before, [$this->directory()])));
    }

    /**
     * @param list<list<mixed>> $lines a value, or a [value, number format] pair for a cell that has a format
     */
    private function formattedWorkbook(array $lines): string
    {
        $path = $this->directory().'/'.bin2hex(random_bytes(4)).'.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);

        foreach ($lines as $line) {
            $writer->addRow(new Row(array_map(fn (mixed $value): Cell => \is_array($value) ? Cell::fromValue($value[0], $this->numberFormat($value[1])) : Cell::fromValue($value), $line)));
        }

        $writer->close();

        return $path;
    }

    /**
     * Writes a smaller size than the real one in the directory of the zip, as a hostile file does.
     */
    private function declareSize(string $path, string $entry, int $size): void
    {
        $data = (string) file_get_contents($path);
        $offset = 0;

        while (false !== ($central = strpos($data, "PK\x01\x02", $offset))) {
            $lengths = unpack('vname/vextra/vcomment', substr($data, $central + 28, 6));
            $name = substr($data, $central + 46, $lengths['name']);
            $offset = $central + 4;

            if ($name !== $entry) {
                continue;
            }

            $data = substr_replace($data, pack('V', $size), $central + 24, 4);
            $local = unpack('Voffset', substr($data, $central + 42, 4))['offset'];
            $data = substr_replace($data, pack('V', $size), $local + 22, 4);
            file_put_contents($path, $data);

            return;
        }

        self::fail('The entry is not in the zip');
    }

    /**
     * A sheet written by hand, the way a hostile file is: no range of dimensions, a line that says how wide it is.
     */
    private function trap(string $spans, string $dimension = ''): string
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static function (string $xml) use ($spans, $dimension): string {
            $sheet = preg_replace(['#<dimension[^>]*/>#', '#<sheetData>#', '#<row r="1"(?: spans="[^"]*")?#'], ['', $dimension.'<sheetData>', '<row r="1" spans="'.$spans.'"'], $xml);

            return (string) $sheet;
        });

        return $path;
    }

    #[DataProvider('impossibleSpans')]
    public function testALineThatAnnouncesAnImpossibleNumberOfColumnsIsRefusedBeforeTheLibraryReadsIt(string $spans, string $dimension): void
    {
        $path = $this->trap($spans, $dimension);

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The workbook announces an impossible number of columns for a line');

        new XlsxFileReader($path);
    }

    public static function impossibleSpans(): iterable
    {
        yield 'far too many' => ['1:2000000000', ''];
        yield 'one too many' => ['1:16385', ''];
        yield 'negative' => ['1:-5', ''];
        yield 'an attribute so long that cutting it costs memory' => ['1:3'.str_repeat(':', 2000), ''];
        yield 'a dimension of one cell, which the library does not count' => ['1:2000000000', '<dimension ref="A1"/>'];
    }

    public function testALineAsWideAsASpreadsheetIsRead(): void
    {
        self::assertSame(['ref'], (new XlsxFileReader($this->trap('1:16384')))->headers());
    }

    public function testASheetIsCheckedUnderWhateverNameTheWorkbookRelatesItBy(): void
    {
        $path = $this->trap('1:2000000000');
        $zip = new \ZipArchive();
        $zip->open($path);
        $zip->renameName('xl/worksheets/sheet1.xml', 'xl/elsewhere.data');
        $zip->addFromString('xl/_rels/workbook.xml.rels', str_replace('worksheets/sheet1.xml', '/xl/elsewhere.data', (string) $zip->getFromName('xl/_rels/workbook.xml.rels')));
        $zip->close();

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The workbook announces an impossible number of columns for a line');

        new XlsxFileReader($path);
    }

    public function testAPartOfTheWorkbookThatIsNotXmlDoesNotRefuseIt(): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);
        $zip = new \ZipArchive();
        $zip->open($path);
        $zip->addFromString('xl/vbaProject.bin', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 600));
        $zip->addFromString('xl/_rels/workbook.xml.rels', str_replace('</Relationships>', '<Relationship Id="rIdMacro" Type="http://schemas.microsoft.com/office/2006/relationships/vbaProject" Target="vbaProject.bin"/></Relationships>', (string) $zip->getFromName('xl/_rels/workbook.xml.rels')));
        $zip->close();

        self::assertSame(['ref'], (new XlsxFileReader($path))->headers());
    }

    #[DataProvider('impossibleLineNumbers')]
    public function testALineNumberNoSpreadsheetHoldsIsRefusedBeforeTheLibraryReadsIt(string $number): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => (string) preg_replace('#<row r="2"#', '<row r="'.$number.'"', $xml));

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The workbook announces a line number that a spreadsheet cannot hold');

        new XlsxFileReader($path);
    }

    public static function impossibleLineNumbers(): iterable
    {
        yield 'far too high' => ['2000000000'];
        yield 'one too high' => ['1048577'];
        yield 'written with an exponent' => ['1e9'];
        yield 'negative' => ['-2'];
        yield 'not a number' => ['two'];
    }

    public function testTheLastLineOfASpreadsheetIsRead(): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace(['<row r="2"', 'r="A2"'], ['<row r="1048576"', 'r="A1048576"'], $xml));

        self::assertEquals([new SourceRow(1048576, ['ref' => 'A1'])], iterator_to_array((new XlsxFileReader($path))->rows(), false));
    }

    public function testAWorkbookWhoseLinesAndCellsGiveNoPositionIsRead(): void
    {
        $path = $this->workbook(['Stock' => [['ref', 'titre'], ['A1', 'Chaise'], ['A2', 'Table']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => (string) preg_replace('#<(row|c) r="[A-Z]*\d+"#', '<$1', $xml));

        self::assertEquals([
            new SourceRow(2, ['ref' => 'A1', 'titre' => 'Chaise']),
            new SourceRow(3, ['ref' => 'A2', 'titre' => 'Table']),
        ], iterator_to_array((new XlsxFileReader($path))->rows(), false));
    }

    public function testAPaddedCellWhosePositionNamesAnImpossibleLineDoesNotCrashTheReader(): void
    {
        $path = $this->formattedWorkbook([['ref'], [[5, '00000000']]]);
        $this->patch($path, 'xl/worksheets/sheet1.xml', static fn (string $xml): string => str_replace('r="A2"', 'r="A99999999999999999999"', $xml));

        self::assertSame(['ref'], (new XlsxFileReader($path))->headers());
    }

    private function declaredSize(string $path, string $entry): int
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::RDONLY);
        $size = (int) ($zip->statName($entry)['size'] ?? -1);
        $zip->close();

        return $size;
    }

    /**
     * What the library alone would produce, without the checks of the reader.
     */
    private function readWithoutOurChecks(string $path): string
    {
        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $reader->open($path);
        $text = '';

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                foreach (method_exists($row, 'getCells') ? $row->getCells() : $row->cells as $cell) {
                    $text .= (string) json_encode($cell->getValue());
                }
            }
        }

        $reader->close();

        return $text;
    }
}
