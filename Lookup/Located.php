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

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;

/**
 * What a row of a file points at in the catalog: the product and the sale element it names,
 * each of them null when the catalog has none yet. The sale element of the reference may also
 * belong to another product than the one the row names: it is then reported apart, never used.
 */
#[Exclude]
final readonly class Located
{
    public function __construct(
        public ?Product $product,
        public ?ProductSaleElements $saleElement,
        public ?ProductSaleElements $elsewhere = null,
    ) {
    }
}
