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

use CsvImporter\Reader\HeaderNames;
use CsvImporter\Reader\UnreadableFileException;
use PHPUnit\Framework\TestCase;

final class HeaderNamesTest extends TestCase
{
    public function testAGroupIsCarriedToTheRightOverTheEmptyCellsOfItsLine(): void
    {
        $names = HeaderNames::compose(
            [0 => 'REF', 1 => 'Dimensions', 2 => '', 3 => '', 4 => 'Prix'],
            [0 => '', 1 => 'Longueur', 2 => 'Largeur', 3 => 'Poids', 4 => 'HT'],
        );

        self::assertSame([0 => 'REF', 1 => 'Dimensions Longueur', 2 => 'Dimensions Largeur', 3 => 'Dimensions Poids', 4 => 'Prix HT'], $names);
    }

    public function testBothPartsAreTrimmedAndAnEmptyPartIsLeftOut(): void
    {
        self::assertSame([0 => 'Poids', 1 => 'Poids Taille', 2 => 'Couleur'], HeaderNames::compose([0 => ' Poids ', 1 => ' ', 2 => 'Couleur'], [0 => ' ', 1 => ' Taille ', 2 => '']));
    }

    public function testAColumnWithNothingInEitherCellHasNoName(): void
    {
        self::assertSame([0 => 'REF', 2 => 'Prix'], HeaderNames::compose([0 => 'REF', 1 => '', 2 => 'Prix'], [0 => '', 1 => '', 2 => '']));
    }

    public function testTwoColumnsWithTheSameComposedNameAreRefused(): void
    {
        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The column "%column" appears twice in the header lines');

        HeaderNames::compose([0 => 'Dimensions', 1 => '', 2 => 'Dimensions'], [0 => 'Poids', 1 => 'Taille', 2 => 'Poids']);
    }

    public function testTheSameTitleUnderTwoGroupsIsNotADuplicate(): void
    {
        self::assertSame([0 => 'Achat HT', 1 => 'Vente HT'], HeaderNames::compose([0 => 'Achat', 1 => 'Vente'], [0 => 'HT', 1 => 'HT']));
    }
}
