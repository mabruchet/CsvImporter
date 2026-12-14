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

namespace CsvImporter\Import;

use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\FeatureProductQuery;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The value a field holds in the database, in the form the events carry: what the importer is
 * about to write and what it has written are compared with it, so every one of them reads it here.
 * Texts are the stored string, categories, brands and templates an identifier, numbers a decimal
 * string with a dot and no useless trailing zero, features the sorted titles of their values joined by "|".
 */
final readonly class StoredValues
{
    private const SEPARATOR = '|';

    public function text(int $productId, string $field, string $locale): ?string
    {
        $stored = ProductI18nQuery::create()->filterById($productId)->filterByLocale($locale)->findOne();

        return match ($field) {
            'title' => $stored?->getTitle(),
            'chapo' => $stored?->getChapo(),
            'description' => $stored?->getDescription(),
            'meta_title' => $stored?->getMetaTitle(),
            'meta_description' => $stored?->getMetaDescription(),
            'meta_keywords' => $stored?->getMetaKeywords(),
            default => null,
        };
    }

    public function product(int $productId, string $field): ?string
    {
        $product = ProductQuery::create()->findPk($productId);
        $identifier = match ($field) {
            'category' => $product?->getDefaultCategoryId(),
            'brand' => $product?->getBrandId(),
            'template' => $product?->getTemplateId(),
            default => null,
        };

        return null === $identifier || 0 === $identifier ? null : (string) $identifier;
    }

    public function saleElement(int $saleElementId, string $field, int $currencyId): ?string
    {
        if ('price' === $field || 'promo_price' === $field) {
            $price = ProductPriceQuery::create()->filterByProductSaleElementsId($saleElementId)->filterByCurrencyId($currencyId)->findOne();

            return self::number('price' === $field ? $price?->getPrice() : $price?->getPromoPrice());
        }

        $saleElement = ProductSaleElementsQuery::create()->findPk($saleElementId);

        return match ($field) {
            'stock' => self::number($saleElement?->getQuantity()),
            'weight' => self::number($saleElement?->getWeight()),
            'ean' => $saleElement?->getEanCode(),
            default => null,
        };
    }

    public function feature(int $productId, int $featureId, string $locale): ?string
    {
        $titles = [];

        foreach (FeatureProductQuery::create()->filterByProductId($productId)->filterByFeatureId($featureId)->find() as $held) {
            if ($held->getIsFreeText()) {
                $titles[] = (string) $held->getFreeTextValue();

                continue;
            }

            $title = FeatureAvI18nQuery::create()->filterById($held->getFeatureAvId())->filterByLocale($locale)->findOne()?->getTitle();
            null === $title || $titles[] = $title;
        }

        return [] === $titles ? null : self::joined($titles);
    }

    /**
     * @param list<string> $titles
     */
    public static function joined(array $titles): string
    {
        sort($titles, \SORT_STRING);

        return implode(self::SEPARATOR, $titles);
    }

    public static function number(float|int|string|null $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $text = rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');

        return '' === $text || '-0' === $text ? '0' : $text;
    }

    public static function identifier(?int $identifier): ?string
    {
        return null === $identifier || 0 === $identifier ? null : (string) $identifier;
    }
}
