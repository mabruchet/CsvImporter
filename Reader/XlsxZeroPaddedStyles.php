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
 * The cell styles of a workbook whose number format fixes the digits of a whole number, such as 00000000: a
 * reference typed as the number 6015162 in such a cell is displayed, and meant, as 06015162. Every other number
 * format leaves the number as it is.
 */
#[Exclude]
final readonly class XlsxZeroPaddedStyles
{
    /**
     * @param string $styles the XML of xl/styles.xml
     *
     * @return array<int, int> the width of the digits, by style index
     */
    public static function widths(string $styles): array
    {
        $formats = [];
        $widths = [];
        $index = 0;
        $inCellFormats = false;
        $previous = libxml_use_internal_errors(true);
        $reader = new \XMLReader();

        try {
            if (!$reader->XML($styles, null, \LIBXML_NONET)) {
                return [];
            }

            while (@$reader->read()) {
                if (\XMLReader::END_ELEMENT === $reader->nodeType) {
                    $inCellFormats = 'cellXfs' === $reader->localName ? false : $inCellFormats;

                    continue;
                }

                if (\XMLReader::ELEMENT !== $reader->nodeType) {
                    continue;
                }

                if ('numFmt' === $reader->localName) {
                    $width = self::widthOf((string) $reader->getAttribute('formatCode'));

                    if (null !== $width) {
                        $formats[(int) $reader->getAttribute('numFmtId')] = $width;
                    }
                } elseif ('cellXfs' === $reader->localName) {
                    $inCellFormats = !$reader->isEmptyElement;
                } elseif ($inCellFormats && 'xf' === $reader->localName) {
                    $width = $formats[(int) $reader->getAttribute('numFmtId')] ?? null;

                    if (null !== $width) {
                        $widths[$index] = $width;
                    }

                    ++$index;
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $widths;
    }

    /**
     * The number of zeros of a format made of zeros only (its first section, colour and condition codes apart).
     */
    private static function widthOf(string $format): ?int
    {
        $positive = explode(';', $format)[0];
        $digits = (string) preg_replace('/\[[^\]]*\]/', '', $positive);

        return 1 === preg_match('/^0{2,}$/', $digits) ? \strlen($digits) : null;
    }
}
