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

namespace CsvImporter\Lookup;

use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ImportMapping;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * Finds the product and the sale element a row is about.
 *
 * A profile that maps an attribute, a parent reference or a grouping describes combinations: a row
 * is one sale element, named by its reference, and the product is named by the parent reference.
 * Any other profile describes products: a row is a product, named by its reference, and it is
 * the sale element of the reference that is looked for only when no product bears it.
 */
#[Exclude]
final class SaleElementLocator
{
    public static function describesCombinations(ImportMapping $mapping): bool
    {
        if (null !== $mapping->grouping || null !== $mapping->headerFor(CatalogField::ProductReference)) {
            return true;
        }

        foreach ($mapping->targets as $target) {
            if (CatalogField::Attribute === $target->field) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $cells
     */
    public static function parentReference(ImportMapping $mapping, array $cells, string $reference): string
    {
        $parent = $mapping->grouping?->parentReferenceOf($cells);

        if (null === $parent) {
            $header = $mapping->headerFor(CatalogField::ProductReference);
            $value = null === $header ? '' : trim($cells[$header] ?? '');
            $parent = '' === $value ? null : $value;
        }

        return $parent ?? $reference;
    }

    /**
     * @param array<string, string> $cells
     */
    public static function locate(ImportMapping $mapping, array $cells, string $reference): Located
    {
        $product = ProductQuery::create()->findOneByRef(self::parentReference($mapping, $cells, $reference));

        if (!self::describesCombinations($mapping)) {
            if (null !== $product) {
                return new Located($product, null);
            }

            $saleElement = ProductSaleElementsQuery::create()->filterByRef($reference)->findOne();

            return new Located($saleElement?->getProduct(), $saleElement);
        }

        $elsewhere = null;

        foreach (ProductSaleElementsQuery::create()->filterByRef($reference)->find() as $candidate) {
            if (null !== $product && $candidate->getProductId() === $product->getId()) {
                return new Located($product, $candidate);
            }

            $elsewhere ??= $candidate;
        }

        return new Located($product, null, $elsewhere);
    }
}
