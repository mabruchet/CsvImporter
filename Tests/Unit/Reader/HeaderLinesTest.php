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
use CsvImporter\Reader\UnreadableFileException;
use CsvImporter\Reader\XlsxFileReader;
use PHPUnit\Framework\TestCase;

final class HeaderLinesTest extends TestCase
{
    use XlsxFixtureTrait;

    private const LINES = [
        ['REF', 'Dimensions', '', '', 'Prix'],
        ['', 'Longueur', 'Largeur', 'Poids', 'HT'],
        ['A1', '10', '5', '2,5', '12,00'],
    ];
    private const NAMES = ['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Dimensions Poids', 'Prix HT'];

    public function testACsvHeaderOnTwoLinesIsNamedFromBoth(): void
    {
        $reader = new CsvFileReader($this->csv(self::LINES), null, 2);
        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame(self::NAMES, $reader->headers());
        self::assertCount(1, $rows);
        self::assertSame(3, $rows[0]->lineNumber);
        self::assertSame(array_combine(self::NAMES, ['A1', '10', '5', '2,5', '12,00']), $rows[0]->cells);
    }

    public function testATrailingSeparatorOnTheLineOfGroupsDoesNotMakeTheDataLinesRefused(): void
    {
        $reader = new CsvFileReader($this->file("REF;Dimensions;;;Prix;\n;Longueur;Largeur;Poids;HT\nA1;10;5;2,5;12,00\nB2;20;6;3,5;15,00\n"), null, 2);
        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame(self::NAMES, $reader->headers());
        self::assertCount(2, $rows);
        self::assertNull($rows[0]->problem);
        self::assertSame(array_combine(self::NAMES, ['A1', '10', '5', '2,5', '12,00']), $rows[0]->cells);
        self::assertNull($rows[1]->problem);
    }

    public function testAGroupOverAColumnThatTheTitlesLineDoesNotHaveStillWidensTheFile(): void
    {
        $reader = new CsvFileReader($this->file("REF;Prix;Remise\n;HT\nA1;12;3\nB2;13\n"), null, 2);
        $rows = iterator_to_array($reader->rows(), false);

        self::assertNull($rows[0]->problem);
        self::assertSame('Expected %expected cells, found %found', $rows[1]->problem);
    }

    public function testAWorkbookWithTheGroupMergedIsNamedFromBoth(): void
    {
        $reader = new XlsxFileReader($this->workbook(['Tarif' => self::LINES], [[1, 1, 3, 1]]), null, XlsxFileReader::MAX_UNCOMPRESSED_BYTES, null, 2);
        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame(self::NAMES, $reader->headers());
        self::assertCount(1, $rows);
        self::assertSame(3, $rows[0]->lineNumber);
        self::assertSame(array_combine(self::NAMES, ['A1', '10', '5', '2,5', '12,00']), $rows[0]->cells);
    }

    public function testAWorkbookWithTheGroupOnlyWrittenInItsFirstCellIsNamedTheSame(): void
    {
        $reader = new XlsxFileReader($this->workbook(['Tarif' => self::LINES]), null, XlsxFileReader::MAX_UNCOMPRESSED_BYTES, null, 2);

        self::assertSame(self::NAMES, $reader->headers());
    }

    public function testAColumnMergedOverBothHeaderLinesKeepsItsNameOnce(): void
    {
        $reader = new XlsxFileReader($this->workbook(['Tarif' => self::LINES], [[0, 1, 0, 2]]), null, XlsxFileReader::MAX_UNCOMPRESSED_BYTES, null, 2);

        self::assertSame(self::NAMES, $reader->headers());
    }

    public function testAMergedGroupStillRefusesTwoColumnsOfOneLine(): void
    {
        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The column "%column" appears twice in the first line');

        new XlsxFileReader($this->workbook(['Tarif' => self::LINES], [[1, 1, 3, 1]]));
    }

    public function testTheFactoryHandsTheNumberOfHeaderLinesOver(): void
    {
        $factory = new ReaderFactory();

        self::assertSame(self::NAMES, $factory->open($this->csv(self::LINES), null, null, null, null, 2)->headers());
        self::assertSame(self::NAMES, $factory->open($this->workbook(['Tarif' => self::LINES]), null, null, null, null, 2)->headers());
        self::assertSame(['REF', 'Dimensions', 'Prix'], $factory->open($this->csv(self::LINES), null, null, null)->headers());
    }

    public function testTwoColumnsComposedTheSameWayAreRefused(): void
    {
        $lines = [['Dimensions', '', 'Dimensions'], ['Poids', 'Taille', 'Poids'], ['1', '2', '3']];

        foreach ([fn () => new CsvFileReader($this->csv($lines), null, 2), fn () => new XlsxFileReader($this->workbook(['Tarif' => $lines]), null, XlsxFileReader::MAX_UNCOMPRESSED_BYTES, null, 2)] as $open) {
            try {
                $open();
                self::fail('the duplicate is refused');
            } catch (UnreadableFileException $exception) {
                self::assertSame('The column "%column" appears twice in the header lines', $exception->getMessage());
            }
        }
    }

    public function testAFileWithASingleLineCannotHaveTwoHeaderLines(): void
    {
        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The header spans two lines and the file has only one');

        new CsvFileReader($this->csv([['REF', 'Prix']]), null, 2);
    }

    public function testAWorkbookWithASingleLineCannotHaveTwoHeaderLines(): void
    {
        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The header spans two lines and the file has only one');

        new XlsxFileReader($this->workbook(['Tarif' => [['REF', 'Prix']]]), null, XlsxFileReader::MAX_UNCOMPRESSED_BYTES, null, 2);
    }

    public function testNoNameOnEitherLineIsRefused(): void
    {
        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The header lines of the file have no column name');

        new CsvFileReader($this->csv([['', ''], ['', ''], ['', ''], ['1', '2']]), null, 2);
    }

    public function testABlankLineBetweenTheTwoHeaderLinesIsSkippedAndTheLineNumbersStayThoseOfTheFile(): void
    {
        $reader = new CsvFileReader($this->file("REF;Prix\n\n;HT\nA1;12\n"), null, 2);
        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame(['REF', 'Prix HT'], $reader->headers());
        self::assertSame(4, $rows[0]->lineNumber);
    }

    public function testASingleHeaderLineIsReadAsBefore(): void
    {
        $reader = new CsvFileReader($this->csv(self::LINES));
        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame(['REF', 'Dimensions', 'Prix'], $reader->headers());
        self::assertSame([2, 3], array_map(static fn ($row) => $row->lineNumber, $rows));
    }

    public function testOnlyOneOrTwoHeaderLinesAreAccepted(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CsvFileReader($this->csv(self::LINES), null, 3);
    }

    /**
     * @param list<list<string>> $lines
     */
    private function csv(array $lines): string
    {
        return $this->file(implode("\n", array_map(static fn (array $line): string => implode(';', $line), $lines))."\n");
    }
}
