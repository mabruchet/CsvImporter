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
 * Refuses a workbook whose lines announce what no spreadsheet holds, before the library reads it.
 *
 * openspout before 5.16.1 allocates as many cells as the "spans" attribute of a line says when the sheet
 * gives no range of dimensions: a file of a few bytes exhausts the memory (GHSA-84qc-g7hh-cwgg). Every
 * openspout hands over an empty line for each number skipped before the "r" attribute of a line: a number
 * far enough keeps the process busy for hours. The checks are made whatever the dimensions say, and on every part the workbook relates to, so that it does
 * not depend on guessing which one the library will take for the sheet. Each part is read as a stream,
 * its unpacked size being bounded by the reader beforehand.
 *
 * A part that is not XML, or breaks off, is left alone: openspout, on the same parser, stops with an
 * error at the same place, so it never reads a line this check has not seen.
 */
#[Exclude]
final readonly class XlsxRowGuard
{
    /** the columns of a spreadsheet, the limit openspout 5.16.1 clamps the attribute to */
    public const MAX_COLUMNS = 16384;

    /** the lines of a spreadsheet */
    public const MAX_LINES = 1048576;

    /** "1:16384" takes seven characters; the format allows a list of ranges */
    private const MAX_SPANS_LENGTH = 1024;

    private const RELATIONSHIPS = 'xl/_rels/workbook.xml.rels';

    public function __construct(private string $path)
    {
    }

    /**
     * @throws UnreadableFileException
     */
    public function assertBounded(): void
    {
        $path = realpath($this->path);
        $zip = new \ZipArchive();

        if (false === $path || true !== $zip->open($path, \ZipArchive::RDONLY)) {
            throw new UnreadableFileException('The file is not a valid Excel workbook: save it again as .xlsx');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            foreach ($this->relatedParts($zip, $path) as $part) {
                $this->assertPartIsBounded($path, $part);
            }
        } finally {
            $zip->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * The parts the relationships of the workbook lead to, named the way openspout names them.
     *
     * @return array<int, string> the name of each part by its position in the archive
     */
    private function relatedParts(\ZipArchive $zip, string $path): array
    {
        $parts = [];

        $reader = false === $zip->locateName(self::RELATIONSHIPS) ? null : $this->open($path, self::RELATIONSHIPS);

        if (null === $reader) {
            return $parts;
        }

        try {
            while (@$reader->read()) {
                if (\XMLReader::ELEMENT !== $reader->nodeType || 'Relationship' !== $reader->localName) {
                    continue;
                }

                $target = (string) $reader->getAttribute('Target');
                $part = ltrim(str_starts_with($target, '/xl/') ? $target : '/xl/'.$target, '/');
                $position = $zip->locateName($part);

                if (false !== $position) {
                    $parts[$position] = $part;
                }
            }
        } finally {
            $reader->close();
        }

        return $parts;
    }

    private function assertPartIsBounded(string $path, string $part): void
    {
        $reader = $this->open($path, $part);

        if (null === $reader) {
            return;
        }

        try {
            while (@$reader->read()) {
                if (\XMLReader::DOC_TYPE === $reader->nodeType) {
                    throw new UnreadableFileException('The workbook declares XML entities, which a spreadsheet never does');
                }

                if (\XMLReader::ELEMENT !== $reader->nodeType || 'row' !== $reader->localName) {
                    continue;
                }

                $line = $reader->getAttribute('r');

                // A line may give no number: it then follows the one before.
                if (null !== $line && (!ctype_digit(trim($line)) || (int) trim($line) > self::MAX_LINES)) {
                    throw new UnreadableFileException('The workbook announces a line number that a spreadsheet cannot hold (%max at most): open it in a spreadsheet program and save it again as .xlsx', ['%max' => (string) self::MAX_LINES]);
                }

                $spans = (string) $reader->getAttribute('spans');
                // Cut in three at most, and only when short: openspout cuts the whole attribute, which costs memory by itself.
                $last = explode(':', substr($spans, 0, self::MAX_SPANS_LENGTH), 3)[1] ?? null;

                if (\strlen($spans) > self::MAX_SPANS_LENGTH || null !== $last && ((int) $last < 0 || (int) $last > self::MAX_COLUMNS)) {
                    throw new UnreadableFileException('The workbook announces an impossible number of columns for a line (%max at most): open it in a spreadsheet program and save it again as .xlsx', ['%max' => (string) self::MAX_COLUMNS]);
                }
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * Null for a part that cannot be opened, which the library cannot open either.
     */
    private function open(string $path, string $part): ?\XMLReader
    {
        $reader = new \XMLReader();

        // Entities are not substituted and nothing is fetched from the network.
        return @$reader->open('zip://'.$path.'#'.$part, null, \LIBXML_NONET) ? $reader : null;
    }
}
