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
 * The same pass notes the cells that a number format of zeros pads, such as 00000000.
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

    public function __construct(private string $path, private ?string $sheet)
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

        if (null === $entry) {
            return [];
        }

        $widths = $this->paddedStyles();

        $previous = libxml_use_internal_errors(true);

        try {
            $reader = new \XMLReader();

            if (!$reader->open('zip://'.$this->path.'#'.$entry, null, \LIBXML_NONET)) {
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

        while (@$reader->read()) {
            if (\XMLReader::ELEMENT === $reader->nodeType) {
                switch ($reader->localName) {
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

        return $column < self::COLUMN_SPAN && $line > 0 && $line <= XlsxRowGuard::MAX_LINES ? $line * self::COLUMN_SPAN + $column : null;
    }

    /**
     * The zip entry of the sheet the import reads, chosen the way the reader chooses it; null when the workbook
     * does not say, which the reader reports by itself.
     */
    private function entryOfSheet(): ?string
    {
        $zip = new \ZipArchive();

        if (true !== $zip->open($this->path, \ZipArchive::RDONLY)) {
            return null;
        }

        try {
            $workbook = $this->smallEntry($zip, self::WORKBOOK);
            $relationships = $this->smallEntry($zip, self::WORKBOOK_RELATIONSHIPS);
        } finally {
            $zip->close();
        }

        if (null === $workbook || null === $relationships) {
            return null;
        }

        $identifier = $this->identifierOfSheet($workbook);
        $target = null === $identifier ? null : $this->targets($relationships)[$identifier] ?? null;

        if (null === $target) {
            return null;
        }

        return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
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

    private function identifierOfSheet(string $workbook): ?string
    {
        $loose = null;
        $previous = libxml_use_internal_errors(true);
        $reader = new \XMLReader();

        try {
            if (!$reader->XML($workbook, null, \LIBXML_NONET)) {
                return null;
            }

            while (@$reader->read()) {
                if (\XMLReader::ELEMENT !== $reader->nodeType || 'sheet' !== $reader->localName) {
                    continue;
                }

                $identifier = $reader->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $name = (string) $reader->getAttribute('name');

                if (null === $identifier) {
                    continue;
                }

                if (null === $this->sheet || $name === $this->sheet) {
                    return $identifier;
                }

                if (0 === strcasecmp(trim($name), trim($this->sheet))) {
                    $loose ??= $identifier;
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $loose;
    }

    /**
     * @return array<string, string>
     */
    private function targets(string $relationships): array
    {
        $targets = [];
        $previous = libxml_use_internal_errors(true);
        $reader = new \XMLReader();

        try {
            if (!$reader->XML($relationships, null, \LIBXML_NONET)) {
                return [];
            }

            while (@$reader->read()) {
                if (\XMLReader::ELEMENT === $reader->nodeType && 'Relationship' === $reader->localName) {
                    $targets[(string) $reader->getAttribute('Id')] = (string) $reader->getAttribute('Target');
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $targets;
    }
}
