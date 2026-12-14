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
use OpenSpout\Common\Entity\Cell\EmptyCell;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A merged range holds its value in the top-left cell only; the other cells of the range come back empty.
 * The value is copied over them as the lines go by, so a column filled by a merge reads the same on every line.
 */
#[Exclude]
final class MergedCells
{
    /** @var list<array{0: int, 1: int, 2: int, 3: int}> */
    private array $pending;
    private int $next = 0;

    /** @var array<int, array{0: int, 1: int, 2: int, 3: int}> */
    private array $active = [];

    /** @var array<int, Cell> */
    private array $values = [];

    /**
     * @param list<array{0: int, 1: int, 2: int, 3: int}> $ranges first column, first line, last column, last line
     */
    public function __construct(array $ranges)
    {
        usort($ranges, static fn (array $left, array $right): int => $left[1] <=> $right[1]);

        $this->pending = $ranges;
    }

    /**
     * @param array<int, Cell> $cells
     *
     * @return array<int, Cell>
     */
    public function fill(int $line, array $cells): array
    {
        while (isset($this->pending[$this->next]) && $this->pending[$this->next][1] <= $line) {
            $this->active[$this->next] = $this->pending[$this->next];
            ++$this->next;
        }

        foreach ($this->active as $key => [$first, $top, $last, $bottom]) {
            if ($bottom < $line) {
                unset($this->active[$key], $this->values[$key]);

                continue;
            }

            if ($top === $line && isset($cells[$first]) && !$cells[$first] instanceof EmptyCell) {
                $this->values[$key] = $cells[$first];
            }

            if (!isset($this->values[$key])) {
                continue;
            }

            for ($column = $top === $line ? $first + 1 : $first; $column <= $last; ++$column) {
                if (!isset($cells[$column]) || $cells[$column] instanceof EmptyCell) {
                    $cells[$column] = $this->values[$key];
                }
            }
        }

        return $cells;
    }
}
