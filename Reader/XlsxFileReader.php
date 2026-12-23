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

namespace CsvImporter\Reader;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Reader\XLSX\Sheet;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Reads one sheet of an Excel workbook as a stream and hands every cell over as text, the way the CSV
 * reader does: a reference such as 06015162 typed as text stays what it was typed.
 */
#[Exclude]
final class XlsxFileReader implements TabularReader
{
    public const MAX_UNCOMPRESSED_BYTES = 512 * 1024 * 1024;
    public const MAX_ENTRIES = 10000;
    public const MAX_COMPRESSION_RATIO = 200;
    public const MAX_MERGED_RANGES = 100000;

    private const RATIO_FLOOR_BYTES = 1048576;
    private const MAX_CELL_BYTES = 1048576;
    private const MAX_COLUMN_INDEX = 16383;
    private const DECLARATION_SCAN_BYTES = 4096;
    private const READ_CHUNK_BYTES = 65536;
    private const MAX_LISTED_SHEETS = 20;

    /** @var array<int, string> */
    private readonly array $columns;
    private readonly int $width;
    private readonly int $headerLine;

    /** @var list<array{0: int, 1: int, 2: int, 3: int}>|null the merged ranges of the sheet, read from the file once */
    private ?array $ranges = null;

    /** @var array<int, int> the width of the digits a zeros number format fixes, by cell position */
    private readonly array $zeroPadded;

    /**
     * @param string|null $decimalSeparator the one the import reads its numbers with: a number typed in a cell is written with it
     *
     * @throws UnreadableFileException
     */
    public function __construct(private readonly string $path, private readonly ?string $sheet = null, private readonly int $maxUncompressedBytes = self::MAX_UNCOMPRESSED_BYTES, private readonly ?string $decimalSeparator = null, private readonly int $headerLines = 1)
    {
        if (!\in_array($headerLines, HeaderNames::LINES, true)) {
            throw new \InvalidArgumentException('headerLines is 1 or 2');
        }

        $this->assertSafeArchive();
        (new XlsxRowGuard($this->path))->assertBounded();

        $header = [];

        foreach ($this->stream(1 === $headerLines) as [$line, $cells]) {
            if (!$this->isEmpty($cells)) {
                $header[] = [$line, $cells];

                if (\count($header) === $headerLines) {
                    break;
                }
            }
        }

        if ([] === $header) {
            throw new UnreadableFileException('The file is empty');
        }

        if (\count($header) < $headerLines) {
            throw new UnreadableFileException('The header spans two lines and the file has only one');
        }

        $this->headerLine = $header[$headerLines - 1][0];
        $columns = [];

        if (1 === $headerLines) {
            foreach ($header[0][1] as $index => $cell) {
                $name = trim($this->textOf($cell) ?? '');

                if ('' === $name) {
                    continue;
                }

                if (\in_array($name, $columns, true)) {
                    throw new UnreadableFileException('The column "%column" appears twice in the first line', ['%column' => $name]);
                }

                $columns[$index] = $name;
            }
        } else {
            $columns = HeaderNames::compose($this->headerTexts($header[0][1]), $this->headerTexts($header[1][1]));
        }

        if ([] === $columns) {
            throw new UnreadableFileException(1 === $headerLines ? 'The first line of the file has no column name' : 'The header lines of the file have no column name');
        }

        $this->columns = $columns;
        $this->width = max(array_map($this->widthOf(...), array_column($header, 1)));

        $this->zeroPadded = (new XlsxFormulaScanner($this->path, $this->sheet))->inspect();
    }

    public function headers(): array
    {
        return array_values($this->columns);
    }

    /**
     * @param array<int, Cell> $cells
     *
     * @return array<int, string>
     */
    private function headerTexts(array $cells): array
    {
        return array_map(fn (Cell $cell): string => trim($this->textOf($cell) ?? ''), $cells);
    }

    public function rows(): \Generator
    {
        foreach ($this->stream() as [$line, $cells]) {
            if ($line <= $this->headerLine || $this->isEmpty($cells)) {
                continue;
            }

            yield $this->toRow($line, $cells);
        }
    }

    /**
     * @param array<int, Cell> $cells
     */
    private function toRow(int $line, array $cells): SourceRow
    {
        $found = $this->widthOf($cells);

        if ($found > $this->width) {
            return new SourceRow($line, [], 'Expected %expected cells, found %found', ['%expected' => $this->width, '%found' => $found]);
        }

        $row = [];

        foreach ($this->columns as $index => $name) {
            $text = $this->textOf($cells[$index] ?? null, $this->zeroPadded[$line * XlsxFormulaScanner::COLUMN_SPAN + $index] ?? null);

            if (null === $text) {
                return new SourceRow($line, [], 'The cell of the column "%column" holds a spreadsheet error', ['%column' => $name]);
            }

            $row[$name] = trim($text);
        }

        return new SourceRow($line, $row);
    }

    /**
     * @param bool $fillMergedCells false hands the cells over as the file holds them: the header of two lines carries a group to the right itself
     *
     * @return \Generator<int, array{0: int, 1: array<int, Cell>}> the line, numbered as in the spreadsheet, and its cells by column index
     *
     * @throws UnreadableFileException
     */
    private function stream(bool $fillMergedCells = true): \Generator
    {
        $reader = new Reader($this->options());

        try {
            $reader->open($this->path);
            $sheet = $this->find($reader);
            $this->ranges ??= $this->rangesOf($sheet);
            $merged = new MergedCells($this->ranges);

            foreach ($sheet->getRowIterator() as $line => $row) {
                $cells = $this->cellsOf($row);

                foreach ($cells as $cell) {
                    if ($this->isTooLong($cell)) {
                        throw new UnreadableFileException('The line %line holds a cell that is far too long', ['%line' => $line]);
                    }
                }

                yield [$line, $fillMergedCells ? $merged->fill($line, $cells) : $cells];
            }
        } catch (OpenSpoutException) {
            throw new UnreadableFileException('The workbook cannot be read: check that it is a valid .xlsx file');
        } finally {
            $reader->close();
        }
    }

    /**
     * openspout 4 takes its settings as public properties, openspout 5 as arguments of the constructor.
     */
    private function options(): Options
    {
        $settings = ['SHOULD_FORMAT_DATES' => false, 'SHOULD_PRESERVE_EMPTY_ROWS' => true, 'SHOULD_LOAD_MERGE_CELLS' => null === $this->ranges];
        $class = new \ReflectionClass(Options::class);

        if ($class->isReadOnly()) {
            return $class->newInstanceArgs($settings);
        }

        $options = $class->newInstance();

        foreach ($settings as $name => $value) {
            $options->{$name} = $value;
        }

        return $options;
    }

    /**
     * openspout 4 hands the cells of a row over with a method, openspout 5 with a public property.
     *
     * @return array<int, Cell>
     */
    private function cellsOf(Row $row): array
    {
        return method_exists($row, 'getCells') ? $row->getCells() : get_object_vars($row)['cells'];
    }

    private function find(Reader $reader): Sheet
    {
        $names = [];
        $loose = null;

        foreach ($reader->getSheetIterator() as $sheet) {
            $names[] = $sheet->getName();

            if (null === $this->sheet || $sheet->getName() === $this->sheet) {
                return $sheet;
            }

            if (0 === strcasecmp(trim($sheet->getName()), trim($this->sheet))) {
                $loose ??= $sheet;
            }
        }

        if (null !== $loose) {
            return $loose;
        }

        $listed = implode(', ', array_map(static fn (string $name): string => '"'.$name.'"', \array_slice($names, 0, self::MAX_LISTED_SHEETS)));

        throw new UnreadableFileException('The sheet "%sheet" is not in the workbook, which holds: %sheets', ['%sheet' => (string) $this->sheet, '%sheets' => $listed.(\count($names) > self::MAX_LISTED_SHEETS ? ', …' : '')]);
    }

    /**
     * @return list<array{0: int, 1: int, 2: int, 3: int}> first column, first line, last column, last line
     */
    private function rangesOf(Sheet $sheet): array
    {
        $references = $sheet->getMergeCells();

        if (\count($references) > self::MAX_MERGED_RANGES) {
            throw new UnreadableFileException('The sheet holds more than %max merged ranges', ['%max' => (string) self::MAX_MERGED_RANGES]);
        }

        $ranges = [];

        foreach ($references as $reference) {
            if (1 !== preg_match('/^([A-Z]{1,3})(\d+):([A-Z]{1,3})(\d+)$/', (string) $reference, $match)) {
                continue;
            }

            $range = [$this->columnIndexOf($match[1]), (int) $match[2], $this->columnIndexOf($match[3]), (int) $match[4]];

            if ($range[0] <= $range[2] && $range[2] <= self::MAX_COLUMN_INDEX && $range[1] <= $range[3]) {
                $ranges[] = $range;
            }
        }

        return $ranges;
    }

    private function columnIndexOf(string $letters): int
    {
        $index = 0;

        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (\ord($letter) - 64);
        }

        return $index - 1;
    }

    private function isTooLong(Cell $cell): bool
    {
        $value = $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue();

        return \is_string($value) && \strlen($value) > self::MAX_CELL_BYTES;
    }

    /**
     * Null for a cell that holds a spreadsheet error such as #N/A, which no import can use.
     */
    private function textOf(?Cell $cell, ?int $zeroPaddedWidth = null): ?string
    {
        if (null === $cell) {
            return '';
        }

        if ($cell instanceof ErrorCell) {
            return null;
        }

        return CellText::of($cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue(), $this->decimalSeparator, $zeroPaddedWidth);
    }

    /**
     * @param array<int, Cell> $cells
     */
    private function widthOf(array $cells): int
    {
        $width = 0;

        foreach ($cells as $index => $cell) {
            if ('' !== trim($this->textOf($cell) ?? '#')) {
                $width = max($width, $index + 1);
            }
        }

        return $width;
    }

    /**
     * @param array<int, Cell> $cells
     */
    private function isEmpty(array $cells): bool
    {
        return 0 === $this->widthOf($cells);
    }

    /**
     * Looks at the zip before anything is read from it: how much it unpacks to, how it is compressed, and
     * whether its XML declares entities, which a workbook never does. The sizes the zip declares can be
     * falsified, so the bytes that really come out of every entry are counted as well: an entry that unpacks
     * to more than it declares is refused as soon as it does, so the declared total is a real one.
     */
    private function assertSafeArchive(): void
    {
        $zip = new \ZipArchive();

        if (true !== $zip->open($this->path, \ZipArchive::RDONLY)) {
            throw new UnreadableFileException('The file is not a valid Excel workbook: save it again as .xlsx');
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new UnreadableFileException('The workbook holds too many files');
            }

            $total = 0;

            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $entry = $zip->statIndex($index);

                if (false === $entry) {
                    throw new UnreadableFileException('The file is not a valid Excel workbook: save it again as .xlsx');
                }

                $total += $entry['size'];

                if ($total > $this->maxUncompressedBytes) {
                    throw new UnreadableFileException('The workbook is larger than %limit MB once unpacked', ['%limit' => (string) round($this->maxUncompressedBytes / 1048576, 1)]);
                }

                if ($entry['size'] > self::RATIO_FLOOR_BYTES && $entry['size'] > self::MAX_COMPRESSION_RATIO * max(1, $entry['comp_size'])) {
                    throw new UnreadableFileException('The workbook is compressed far more than a spreadsheet ever is');
                }
            }

            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $name = (string) $zip->getNameIndex($index);

                $this->assertUnpacksToWhatItDeclares($zip, $name, (int) ($zip->statIndex($index)['size'] ?? 0));
                $this->assertNoDeclaration($zip, $name);
            }
        } finally {
            $zip->close();
        }
    }

    private function assertUnpacksToWhatItDeclares(\ZipArchive $zip, string $name, int $declared): void
    {
        if (str_ends_with($name, '/')) {
            return;
        }

        $stream = $zip->getStream($name);

        if (false === $stream) {
            return;
        }

        $count = 0;

        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::READ_CHUNK_BYTES);

                if (false === $chunk || '' === $chunk) {
                    break;
                }

                $count += \strlen($chunk);

                if ($count > $declared) {
                    throw new UnreadableFileException('The file is not a valid Excel workbook: save it again as .xlsx');
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * An XML part is read as XML up to its first element: a declaration of entities sits before it, however
     * much padding comes first. The first bytes are looked at as text as well, for a prologue the parser refuses.
     */
    private function assertNoDeclaration(\ZipArchive $zip, string $name): void
    {
        if (1 !== preg_match('/\.(xml|rels|vml)$/i', $name)) {
            return;
        }

        $stream = $zip->getStream($name);

        if (false === $stream) {
            return;
        }

        $head = (string) fread($stream, self::DECLARATION_SCAN_BYTES);
        fclose($stream);

        if (false !== stripos($head, '<!DOCTYPE') || false !== stripos($head, '<!ENTITY') || $this->declaresBeforeTheFirstElement($name)) {
            throw new UnreadableFileException('The workbook declares XML entities, which a spreadsheet never does');
        }
    }

    private function declaresBeforeTheFirstElement(string $name): bool
    {
        $previous = libxml_use_internal_errors(true);
        $reader = new \XMLReader();

        try {
            if (!$reader->open('zip://'.$this->path.'#'.$name, null, \LIBXML_NONET)) {
                return false;
            }

            while (@$reader->read()) {
                if (\XMLReader::DOC_TYPE === $reader->nodeType) {
                    return true;
                }

                if (\XMLReader::ELEMENT === $reader->nodeType) {
                    return false;
                }
            }

            return false;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
