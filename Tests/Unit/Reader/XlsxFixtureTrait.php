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

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

trait XlsxFixtureTrait
{
    use TemporaryFileTrait;

    /**
     * @param array<string, list<list<mixed>>>                     $sheets lines by sheet name
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4?: int}> $merges first column (from 0), first line (from 1), last column, last line, sheet index
     */
    private function workbook(array $sheets, array $merges = [], bool $sharedStrings = false): string
    {
        $options = new Options();
        $options->SHOULD_USE_INLINE_STRINGS = !$sharedStrings;

        foreach ($merges as $merge) {
            $options->mergeCells($merge[0], $merge[1], $merge[2], $merge[3], $merge[4] ?? 0);
        }

        $path = $this->directory().'/'.bin2hex(random_bytes(4)).'.xlsx';
        $writer = new Writer($options);
        $writer->openToFile($path);

        $first = true;

        foreach ($sheets as $name => $lines) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName((string) $name);
            $first = false;

            foreach ($lines as $line) {
                $writer->addRow(new Row(array_map(static fn (mixed $value): Cell => Cell::fromValue($value, $value instanceof \DateTimeInterface ? (new Style())->setFormat('yyyy-mm-dd hh:mm:ss') : null), $line)));
            }
        }

        $writer->close();

        return $path;
    }

    /**
     * Rewrites one XML entry of a workbook, which the writer cannot produce by itself (a cached formula result,
     * a hostile declaration).
     */
    private function patch(string $path, string $entry, callable $change): void
    {
        $zip = new \ZipArchive();
        $zip->open($path);
        $zip->addFromString($entry, $change((string) $zip->getFromName($entry)));
        $zip->close();
    }
}
