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

final readonly class ReaderFactory
{
    private const ZIP_SIGNATURE = "PK\x03\x04";

    /**
     * The spreadsheet or the CSV file at the path, told apart by its extension and its first bytes. The decimal
     * separator of the import is the one a number typed in a spreadsheet cell is handed over with.
     *
     * @throws UnreadableFileException
     */
    public function open(string $path, ?string $delimiter, ?string $encoding, ?string $sheet, ?string $decimalSeparator = null): TabularReader
    {
        if ('xlsx' === strtolower(pathinfo($path, \PATHINFO_EXTENSION))) {
            if (!$this->isZip($path)) {
                throw new UnreadableFileException('The file is not a valid Excel workbook: save it again as .xlsx');
            }

            return new XlsxFileReader($path, $sheet, XlsxFileReader::MAX_UNCOMPRESSED_BYTES, $decimalSeparator);
        }

        return new CsvFileReader($path, (new CsvDialectDetector())->resolve($path, $delimiter, $encoding));
    }

    /**
     * The separator numbers are read with: the one the import declares, and for a workbook that declares none the
     * dot, since a number typed in a cell is handed over with a dot and is never ambiguous.
     */
    public function decimalSeparatorOf(string $path, ?string $declared): ?string
    {
        return null === $declared && 'xlsx' === strtolower(pathinfo($path, \PATHINFO_EXTENSION)) ? '.' : $declared;
    }

    private function isZip(string $path): bool
    {
        $handle = @fopen($path, 'r');

        if (false === $handle) {
            throw new UnreadableFileException('The file cannot be read');
        }

        $signature = fread($handle, \strlen(self::ZIP_SIGNATURE));
        fclose($handle);

        return self::ZIP_SIGNATURE === $signature;
    }
}
