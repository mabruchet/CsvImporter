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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Looks, as a stream, at the XML of one sheet for a formula the workbook holds no result for. A spreadsheet
 * program always stores the result next to the formula; a workbook written by a library may not, and the
 * cell would then be read as zero, which is indistinguishable from a real zero. A formula whose result is
 * a text that happens to be empty is stored as an empty value of the text type, and is a result.
 *
 * The same pass notes the cells that a number format of zeros pads, such as 00000000, and refuses a row whose
 * "spans" attribute no spreadsheet can hold: openspout allocates as many cells as it asks for (GHSA-84qc-g7hh-cwgg),
 * so the pass runs before the library reads a row.
 */
#[Exclude]
final readonly class XlsxFormulaScanner
{
    private const WORKBOOK = 'xl/workbook.xml';
    private const WORKBOOK_RELATIONSHIPS = 'xl/_rels/workbook.xml.rels';
    private const STYLES = 'xl/styles.xml';
    private const MAX_SMALL_ENTRY_BYTES = 4194304;

    /** the cells of a line are told apart by their column index, which stays under this span */
    public const COLUMN_SPAN = 16384;

    /** the lines of a spreadsheet */
    public const MAX_LINES = 1048576;

    /**
     * @param string|int|null $sheet the name of the sheet or its position in the workbook, the first one when null
     */
    public function __construct(private string $path, private string|int|null $sheet)
    {
    }

    /**
     * @return array<int, int> the width of the digits of every cell a zeros format pads, by line * COLUMN_SPAN + column index
     *
     * @throws UnreadableFileException
     */
    public function inspect(): array
    {
        $entry = $this->entryOfSheet();
        $widths = $this->paddedStyles();

        $previous = libxml_use_internal_errors(true);

        try {
            $reader = null === $entry ? null : $this->openEntry($entry);

            if (null === $reader) {
                throw new UnreadableFileException('The workbook cannot be read: check that it is a valid .xlsx file');
            }

            try {
                $padded = $this->scan($reader, $widths);
            } finally {
                $reader->close();
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $padded;
    }

    /**
     * @param array<int, int> $widths the width of the digits by style index
     *
     * @return array<int, int>
     */
    private function scan(\XMLReader $reader, array $widths): array
    {
        $padded = [];
        $reference = null;
        $hasFormula = false;
        $hasValue = false;
        $isText = false;
        $value = '';
        $inValue = false;
        $line = 0;

        while (@$reader->read()) {
            if (\XMLReader::ELEMENT === $reader->nodeType) {
                switch ($reader->localName) {
                    case 'row':
                        $number = $reader->getAttribute('r');
                        $this->assertPlausibleNumber($number);
                        $line = null === $number ? $line + 1 : (int) $number;
                        $this->assertPlausibleSpans($reader->getAttribute('spans'), $line);

                        break;
                    case 'c':
                        $reference = $reader->getAttribute('r') ?? '?';
                        $type = $reader->getAttribute('t');
                        $hasFormula = false;
                        $hasValue = false;
                        $isText = 'str' === $type;
                        $value = '';

                        if ([] !== $widths && (null === $type || 'n' === $type) && !$reader->isEmptyElement) {
                            $width = $widths[(int) $reader->getAttribute('s')] ?? null;
                            $position = null === $width ? null : $this->positionOf($reference);

                            if (null !== $position) {
                                $padded[$position] = $width;
                            }
                        }

                        if ($reader->isEmptyElement) {
                            $reference = null;
                        }

                        break;
                    case 'f':
                        $hasFormula = null !== $reference;

                        break;
                    case 'v':
                        $hasValue = $hasValue || null !== $reference;
                        $inValue = null !== $reference && !$reader->isEmptyElement;

                        break;
                }

                continue;
            }

            if ($inValue && \in_array($reader->nodeType, [\XMLReader::TEXT, \XMLReader::CDATA, \XMLReader::SIGNIFICANT_WHITESPACE, \XMLReader::WHITESPACE], true)) {
                $value .= $reader->value;

                continue;
            }

            if (\XMLReader::END_ELEMENT !== $reader->nodeType) {
                continue;
            }

            if ('v' === $reader->localName) {
                $inValue = false;
            } elseif ('c' === $reader->localName && null !== $reference) {
                if ($hasFormula && (!$hasValue || (!$isText && '' === trim($value)))) {
                    throw new UnreadableFileException('The cell %cell holds a formula without a result: open the workbook in a spreadsheet program and save it again', ['%cell' => $reference]);
                }

                $reference = null;
            }
        }

        if (\count(libxml_get_errors()) > 0) {
            throw new UnreadableFileException('The workbook cannot be read: check that it is a valid .xlsx file');
        }

        return $padded;
    }

    /**
     * openspout, 4 and 5 alike, hands over an empty line for each number skipped: one far enough keeps the process busy for hours.
     *
     * @throws UnreadableFileException
     */
    private function assertPlausibleNumber(?string $number): void
    {
        if (null !== $number && (!ctype_digit(trim($number)) || (int) trim($number) > self::MAX_LINES)) {
            throw new UnreadableFileException('The workbook announces a line number that a spreadsheet cannot hold (%max at most): open it in a spreadsheet program and save it again as .xlsx', ['%max' => (string) self::MAX_LINES]);
        }
    }

    /**
     * "first:last", or several of them; neither Excel nor LibreOffice writes anything else.
     *
     * @throws UnreadableFileException
     */
    private function assertPlausibleSpans(?string $spans, int $line): void
    {
        if (null === $spans || '' === $spans) {
            return;
        }

        $ranges = preg_split('/\s+/', $spans, -1, \PREG_SPLIT_NO_EMPTY) ?: [''];

        foreach ($ranges as $range) {
            if (1 !== preg_match('/^(\d{1,5}):(\d{1,5})$/D', $range, $match) || (int) $match[1] > (int) $match[2] || (int) $match[2] > self::COLUMN_SPAN) {
                throw new UnreadableFileException('The line %line declares a span of columns that a spreadsheet cannot hold', ['%line' => $line]);
            }
        }
    }

    /**
     * @return array<int, int> the width of the digits by style index, empty when no style pads
     */
    private function paddedStyles(): array
    {
        $zip = new \ZipArchive();

        if (true !== $zip->open($this->path, \ZipArchive::RDONLY)) {
            return [];
        }

        try {
            $styles = $this->smallEntry($zip, self::STYLES);
        } finally {
            $zip->close();
        }

        return null === $styles ? [] : XlsxZeroPaddedStyles::widths($styles);
    }

    private function positionOf(string $reference): ?int
    {
        if (1 !== preg_match('/^([A-Z]{1,3})(\d+)$/', $reference, $match)) {
            return null;
        }

        $column = 0;

        foreach (str_split($match[1]) as $letter) {
            $column = $column * 26 + (\ord($letter) - 64);
        }

        --$column;
        $line = (int) $match[2];

        return $column < self::COLUMN_SPAN && $line > 0 && $line <= self::MAX_LINES ? $line * self::COLUMN_SPAN + $column : null;
    }

    /**
     * The zip entry of the sheet the import reads, resolved the way openspout resolves it, so that what is
     * checked is what is read; null when the workbook does not say.
     */
    private function entryOfSheet(): ?string
    {
        $identifier = $this->identifierOfSheet();
        $target = null === $identifier ? null : $this->targetOf($identifier);

        return null === $target ? null : ltrim($target, '/');
    }

    private function openEntry(string $name): ?\XMLReader
    {
        $reader = new \XMLReader();

        return @$reader->open('zip://'.$this->path.'#'.$name, null, \LIBXML_NONET) ? $reader : null;
    }

    private function smallEntry(\ZipArchive $zip, string $name): ?string
    {
        $stat = $zip->statName($name);

        if (false === $stat || $stat['size'] > self::MAX_SMALL_ENTRY_BYTES) {
            return null;
        }

        $content = $zip->getFromName($name);

        return false === $content ? null : $content;
    }

    private function identifierOfSheet(): ?string
    {
        $loose = null;
        $position = 0;
        $previous = libxml_use_internal_errors(true);
        $reader = $this->openEntry(self::WORKBOOK);

        try {
            while (null !== $reader && @$reader->read()) {
                if (\XMLReader::END_ELEMENT === $reader->nodeType && 'sheets' === $reader->localName) {
                    break;
                }

                if (\XMLReader::ELEMENT !== $reader->nodeType || 'sheet' !== $reader->localName) {
                    continue;
                }

                $identifier = $reader->getAttribute('r:id');
                $name = (string) $reader->getAttribute('name');

                if (null === $this->sheet || $position++ === $this->sheet || $name === $this->sheet) {
                    return $identifier;
                }

                if (\is_string($this->sheet) && 0 === strcasecmp(trim($name), trim($this->sheet))) {
                    $loose ??= $identifier;
                }
            }
        } finally {
            $reader?->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $loose;
    }

    /**
     * The first relationship of the sheet whose target is relative to xl/ wins, as in openspout.
     */
    private function targetOf(string $identifier): ?string
    {
        $target = null;
        $previous = libxml_use_internal_errors(true);
        $reader = $this->openEntry(self::WORKBOOK_RELATIONSHIPS);

        try {
            while (null !== $reader && @$reader->read()) {
                if (\XMLReader::ELEMENT !== $reader->nodeType || 'Relationship' !== $reader->localName || $reader->getAttribute('Id') !== $identifier) {
                    continue;
                }

                $target = (string) $reader->getAttribute('Target');

                if (!str_starts_with($target, '/xl/')) {
                    return '/xl/'.$target;
                }
            }
        } finally {
            $reader?->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $target;
    }
}
