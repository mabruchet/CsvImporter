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

namespace CsvImporter\Tests\Unit\Mapping;

use CsvImporter\Mapping\DefaultCombination;
use CsvImporter\Mapping\Grouping;
use PHPUnit\Framework\TestCase;

final class GroupingTest extends TestCase
{
    public function testTheReferenceIsGeneratedFromTheKeyColumns(): void
    {
        $grouping = new Grouping(null, ['Casque Jet', 'Noir'], 'P-');
        $expected = 'P-'.strtoupper(substr(hash('sha256', mb_strtolower("Casque Jet\x1FNoir")), 0, 12));

        self::assertSame($expected, $grouping->parentReferenceOf(['Casque Jet' => 'Casque Jet', 'Noir' => 'Noir']));
    }

    public function testTheValuesOfTheColumnsAreTheOnesOfTheRow(): void
    {
        $grouping = new Grouping(null, ['Modèle', 'Couleur'], 'P-');
        $expected = 'P-'.strtoupper(substr(hash('sha256', mb_strtolower("Casque Jet\x1FNoir")), 0, 12));

        self::assertSame($expected, $grouping->parentReferenceOf(['Modèle' => 'Casque Jet', 'Couleur' => 'Noir', 'Taille' => 'M']));
        self::assertMatchesRegularExpression('/^P-[0-9A-F]{12}$/', $expected);
    }

    public function testTheReferenceIsStableAndIgnoresCaseAndEdgeSpaces(): void
    {
        $grouping = new Grouping(null, ['Modèle', 'Couleur'], 'P-');
        $first = $grouping->parentReferenceOf(['Modèle' => 'Casque Jet', 'Couleur' => 'Noir']);

        self::assertSame($first, $grouping->parentReferenceOf(['Modèle' => 'Casque Jet', 'Couleur' => 'Noir']));
        self::assertSame($first, $grouping->parentReferenceOf(['Modèle' => '  CASQUE JET ', 'Couleur' => "noir\t"]));
        self::assertNotSame($first, $grouping->parentReferenceOf(['Modèle' => 'Casque Jet', 'Couleur' => 'Blanc']));
    }

    public function testTheOrderOfTheKeyColumnsMatters(): void
    {
        $row = ['A' => 'x', 'B' => 'y'];

        self::assertNotSame((new Grouping(null, ['A', 'B']))->parentReferenceOf($row), (new Grouping(null, ['B', 'A']))->parentReferenceOf($row));
    }

    public function testARowWithoutKeyValuesNamesNoParent(): void
    {
        self::assertNull((new Grouping(null, ['A', 'B'], 'P-'))->parentReferenceOf(['A' => ' ', 'B' => '']));
        self::assertNull((new Grouping(null, ['A', 'B'], 'P-'))->parentReferenceOf([]));
    }

    public function testTheParentColumnGivesTheReferenceAsItIsWritten(): void
    {
        $grouping = new Grouping('REF_PARENT');

        self::assertSame('CAS-01', $grouping->parentReferenceOf(['REF_PARENT' => ' CAS-01 ']));
        self::assertNull($grouping->parentReferenceOf(['REF_PARENT' => '  ']));
        self::assertNull($grouping->parentReferenceOf([]));
    }

    public function testTheDefaultCombinationRanksCaseApart(): void
    {
        $default = new DefaultCombination('Taille', ['M', '38', 'Xl']);

        self::assertSame(0, $default->rankOf('m'));
        self::assertSame(1, $default->rankOf(' 38 '));
        self::assertSame(2, $default->rankOf('XL'));
        self::assertSame(3, $default->rankOf('XXL'));
        self::assertSame(0, (new DefaultCombination('Taille', []))->rankOf('M'));
    }
}
