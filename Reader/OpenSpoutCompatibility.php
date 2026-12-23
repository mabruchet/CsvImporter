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
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What differs for the reader between openspout 4 and 5: in 4 the options are public properties and a row has
 * a getter for its cells, in 5 the options are read-only arguments of the constructor and the cells a property.
 */
#[Exclude]
final class OpenSpoutCompatibility
{
    public static function readerOptions(bool $loadMergeCells): Options
    {
        $settings = [
            'SHOULD_FORMAT_DATES' => false,
            'SHOULD_PRESERVE_EMPTY_ROWS' => true,
            'SHOULD_LOAD_MERGE_CELLS' => $loadMergeCells,
        ];

        if (method_exists(Options::class, '__construct')) {
            return new Options(...$settings);
        }

        $options = new Options();

        foreach ($settings as $name => $value) {
            $options->{$name} = $value;
        }

        return $options;
    }

    /**
     * @return array<int, Cell>
     */
    public static function cellsOf(Row $row): array
    {
        return method_exists($row, 'getCells') ? $row->getCells() : $row->cells;
    }
}
