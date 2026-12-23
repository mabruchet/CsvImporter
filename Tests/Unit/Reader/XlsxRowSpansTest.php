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

use CsvImporter\Reader\UnreadableFileException;
use CsvImporter\Reader\XlsxFileReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * openspout allocates as many cells as the "spans" attribute of a row asks for (GHSA-84qc-g7hh-cwgg), and the
 * 4.x line, the only one that installs on PHP 8.3, is not fixed: the reader checks it before the library reads a row.
 */
final class XlsxRowSpansTest extends TestCase
{
    use XlsxFixtureTrait;

    private const REFUSAL = 'The line %line declares a span of columns that a spreadsheet cannot hold';
    private const SHEET = 'xl/worksheets/sheet1.xml';

    /**
     * @return iterable<string, array{0: string, 1: int, 2: bool}>
     */
    public static function hostileSpans(): iterable
    {
        $spans = [
            'far too wide' => '1:999999999',
            'one column too many' => '1:16385',
            'negative end' => '1:-1',
            'negative start' => '-3:2',
            'written backwards' => '5:2',
            'exponent the library would expand' => '1:1e9',
            'no colon' => '999999999',
            'second range too wide' => '1:2 3:999999999',
        ];

        foreach ($spans as $name => $value) {
            yield $name.', header line, no dimension' => [$value, 1, false];
            yield $name.', data line, no dimension' => [$value, 3, false];
            yield $name.', data line, with a dimension' => [$value, 3, true];
        }
    }

    #[DataProvider('hostileSpans')]
    public function testARowWithImpossibleSpansIsRefused(string $spans, int $line, bool $dimension): void
    {
        $path = $this->stock();
        $this->declareSpans($path, self::SHEET, $line, $spans, $dimension);

        try {
            iterator_to_array((new XlsxFileReader($path))->rows(), false);
            self::fail('The spans are refused');
        } catch (UnreadableFileException $unreadable) {
            self::assertSame(self::REFUSAL, $unreadable->getMessage());
            self::assertSame(['%line' => $line], $unreadable->parameters);
        }
    }

    public function testTheSpansOfASpreadsheetAreRead(): void
    {
        $path = $this->stock();
        $this->declareSpans($path, self::SHEET, 1, '1:2', false);
        $this->declareSpans($path, self::SHEET, 3, '1:16384', false);

        $rows = iterator_to_array((new XlsxFileReader($path))->rows(), false);

        self::assertSame([['ref' => 'A1', 'titre' => 'Mug'], ['ref' => 'A2', 'titre' => 'Bol']], array_column($rows, 'cells'));
    }

    public function testTheSpansOfTheSheetThatIsReadAreChecked(): void
    {
        $path = $this->workbook(['First' => [['ref'], ['A1']], 'Stock' => [['ref'], ['B1']]]);
        $this->declareSpans($path, 'xl/worksheets/sheet2.xml', 2, '1:999999999', false);

        $this->expectExceptionObject(new UnreadableFileException(self::REFUSAL, ['%line' => 2]));

        new XlsxFileReader($path, 'stock');
    }

    /**
     * The library keeps the first relationship that carries the identifier of the sheet: the check reads the same one.
     */
    public function testTheCheckReadsTheEntryTheLibraryReads(): void
    {
        $path = $this->workbook(['Stock' => [['ref'], ['A1']], 'Other' => [['ref'], ['B1']]]);
        $this->declareSpans($path, self::SHEET, 2, '1:999999999', false);
        $this->patch($path, 'xl/_rels/workbook.xml.rels', static function (string $xml): string {
            self::assertSame(1, preg_match('/<Relationship Id="([^"]+)"[^>]*Target="worksheets\/sheet1\.xml"[^>]*\/>/', $xml, $first));

            return str_replace('</Relationships>', str_replace('sheet1.xml', 'sheet2.xml', $first[0]).'</Relationships>', $xml);
        });

        $this->expectExceptionObject(new UnreadableFileException(self::REFUSAL, ['%line' => 2]));

        new XlsxFileReader($path);
    }

    private function stock(): string
    {
        return $this->workbook(['Stock' => [['ref', 'titre'], ['A1', 'Mug'], ['A2', 'Bol']]]);
    }

    private function declareSpans(string $path, string $entry, int $line, string $spans, bool $dimension): void
    {
        $this->patch($path, $entry, static function (string $xml) use ($line, $spans, $dimension): string {
            $xml = (string) preg_replace('/<dimension [^>]*\/>/', '', $xml);

            if ($dimension) {
                $xml = str_replace('<sheetData', '<dimension ref="A1:B3"/><sheetData', $xml);
            }

            $xml = (string) preg_replace('/(<row r="'.$line.'")(?: spans="[^"]*")?/', '$1 spans="'.$spans.'"', $xml, -1, $count);
            self::assertSame(1, $count, 'the row is in the fixture');

            return $xml;
        });
    }
}
