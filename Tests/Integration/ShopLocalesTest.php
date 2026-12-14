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

namespace CsvImporter\Tests\Integration;

use CsvImporter\Import\ImportMode;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Mapping\ShopLocales;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Test\IntegrationTestCase;

final class ShopLocalesTest extends IntegrationTestCase
{
    public function testTheLanguagesAreThoseOfTheShop(): void
    {
        $shop = new ShopLocales();

        self::assertSame(Lang::getDefaultLanguage()->getLocale(), $shop->default());
        self::assertContains($shop->default(), $shop->active());
        self::assertSame(LangQuery::create()->filterByActive(1)->count(), \count($shop->active()));
    }

    public function testTheValidatorFromTheContainerKnowsTheLanguagesOfTheShop(): void
    {
        $validator = $this->getService(MappingValidator::class);
        $default = Lang::getDefaultLanguage()->getLocale();

        $issues = $validator->validate(new ImportMapping([
            'Réf' => new ColumnTarget(CatalogField::Reference),
            'A' => new ColumnTarget(CatalogField::Title),
            'B' => new ColumnTarget(CatalogField::Title, null, $default),
            'C' => new ColumnTarget(CatalogField::Description, null, 'xx_XX'),
        ]), ImportMode::CreateOrUpdate);

        self::assertSame(
            ['The field "%field" is mapped to several columns', 'The language "%locale" of the column "%column" is not a language of the shop'],
            array_map(static fn ($issue): string => $issue->key, $issues),
        );
    }
}
