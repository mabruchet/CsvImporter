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

/**
 * Column names of a file whose header spans two lines: a line of groups, often over merged cells, then the line
 * of the columns. A group holds from its cell to the right for as long as the cells of its line stay empty, and a
 * column is named after its group and its own title. A column whose two cells are empty has no name.
 */
final class HeaderNames
{
    public const LINES = [1, 2];

    /**
     * @param array<int, string> $groups the cells of the first header line by column index
     * @param array<int, string> $titles the cells of the second header line by column index
     *
     * @return array<int, string> the names by column index, without the unnamed columns
     *
     * @throws UnreadableFileException when two columns end up with the same name
     */
    public static function compose(array $groups, array $titles): array
    {
        $last = max([-1, ...array_keys($groups), ...array_keys($titles)]);
        $names = [];
        $group = '';

        for ($index = 0; $index <= $last; ++$index) {
            $own = trim($groups[$index] ?? '');
            $title = trim($titles[$index] ?? '');

            if ('' !== $own) {
                $group = $own;
            }

            if ('' === $title && '' === $own) {
                continue;
            }

            $name = trim($group.('' !== $title ? ' '.$title : ''));

            if (\in_array($name, $names, true)) {
                throw new UnreadableFileException('The column "%column" appears twice in the header lines', ['%column' => $name]);
            }

            $names[$index] = $name;
        }

        return $names;
    }
}
