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

namespace CsvImporter\Mapping;

use Thelia\Model\Lang;
use Thelia\Model\LangQuery;

/**
 * The languages of the shop: the one a text without language is written in, and the ones a column may name.
 */
final readonly class ShopLocales
{
    /**
     * @param (\Closure(): array{default: string, active: list<string>})|null $source replaces the lookup in the database
     */
    public function __construct(private ?\Closure $source = null)
    {
    }

    public function default(): string
    {
        return $this->read()['default'];
    }

    /**
     * @return list<string>
     */
    public function active(): array
    {
        return $this->read()['active'];
    }

    /**
     * @return array{default: string, active: list<string>}
     */
    private function read(): array
    {
        if (null !== $this->source) {
            return ($this->source)();
        }

        $active = [];

        foreach (LangQuery::create()->filterByActive(1)->find() as $language) {
            $active[] = (string) $language->getLocale();
        }

        return ['default' => Lang::getDefaultLanguage()->getLocale(), 'active' => $active];
    }
}
