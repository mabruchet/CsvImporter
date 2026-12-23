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

use CsvImporter\Lookup\CatalogLookup;
use CsvImporter\Lookup\Located;
use CsvImporter\Lookup\Resolved;
use CsvImporter\Lookup\SaleElementLocator;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\CategoryPath;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Parsing\InvalidNumberException;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Reader\SourceRow;
use CsvImporter\Report\Refusal;
use CsvImporter\Report\ReportMessage;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Catalog\Product\DTO\ProductFeatureDTO;
use Thelia\Domain\Catalog\Product\DTO\ProductSeoDTO;
use Thelia\Domain\Catalog\Product\DTO\ProductUpdateDTO;
use Thelia\Domain\Catalog\Product\DTO\ProductWithPSECreateDTO;
use Thelia\Domain\Catalog\Product\DTO\PSECreateDTO;
use Thelia\Domain\Catalog\Product\DTO\PSEUpdateDTO;
use Thelia\Domain\Catalog\Product\Identifier\Gtin;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Domain\Catalog\Product\PSEFacade;
use Thelia\Log\Tlog;
use Thelia\Model\AttributeAvI18nQuery;
use Thelia\Model\AttributeCombinationQuery;
use Thelia\Model\FeatureProductQuery;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;

final readonly class RowProcessor
{
    private const PRECISION = 6;
    private const MAX_NAME_LENGTH = 255;
    private const MAX_REASON_LENGTH = 300;
    private const BOUNDED_FIELDS = [CatalogField::Reference, CatalogField::ProductReference, CatalogField::Title, CatalogField::MetaTitle, CatalogField::Brand, CatalogField::Template];
    private const MAX_QUOTED_CODE_LENGTH = 80;

    public function __construct(
        private ProductFacade $products,
        private PSEFacade $saleElements,
        private NumberParser $numbers,
        private HtmlCleaner $htmlCleaner,
        private EventDispatcherInterface $dispatcher,
        private StoredValues $stored,
    ) {
    }

    public function process(SourceRow $row, ImportMapping $mapping, ImportOptions $options, CatalogLookup $lookup): RowResult
    {
        $reference = $this->text($row, $mapping, CatalogField::Reference);

        try {
            if (null !== $row->problem) {
                throw new Refusal(new ReportMessage($row->problem, $row->problemParameters));
            }

            if (null === $reference) {
                throw new Refusal(new ReportMessage('The reference is missing'));
            }

            $notes = [];
            $numbers = $this->readNumbers($row, $mapping, $options, $notes);
            $this->assertLengths($row, $mapping);
            $located = SaleElementLocator::locate($mapping, $row->cells, $reference);

            if (null !== $located->elsewhere) {
                throw new Refusal(new ReportMessage('The sale element "%reference" belongs to the product "%owner", not to "%parent"', ['%reference' => $reference, '%owner' => (string) $located->elsewhere->getProduct()?->getRef(), '%parent' => SaleElementLocator::parentReference($mapping, $row->cells, $reference)]));
            }

            $combinations = SaleElementLocator::describesCombinations($mapping);
            $updates = null !== $located->saleElement || (null !== $located->product && !$combinations);

            if (!$updates && !$options->mode->allowsCreation()) {
                return new RowResult($row->lineNumber, RowOutcome::Skipped, $reference, new ReportMessage($combinations ? 'The combination does not exist and this import only updates' : 'The product does not exist and this import only updates'));
            }

            if ($updates && !$options->mode->allowsUpdate()) {
                return new RowResult($row->lineNumber, RowOutcome::Skipped, $reference, new ReportMessage($combinations ? 'The combination already exists and this import only creates' : 'The product already exists and this import only creates'));
            }

            $updates ? $this->assertUpdatable($located, $combinations, $numbers, $row, $mapping) : $this->assertCreatable($row, $mapping, $options, $numbers, null !== $located->product);
        } catch (Refusal $refusal) {
            return new RowResult($row->lineNumber, RowOutcome::Failed, $reference, $refusal->report);
        }

        $connection = $options->dryRun ? null : Propel::getWriteConnection(ProductTableMap::DATABASE_NAME);
        $connection?->beginTransaction();
        $journal = new WriteJournal($this->dispatcher, $this->stored, $options, $row->lineNumber);

        try {
            $result = $this->apply($row, $mapping, $options, $lookup, $reference, $numbers, $located, $journal);

            // The listeners hear of the row before it is committed: one that fails takes the row back with it.
            if (RowOutcome::Created === $result->outcome || RowOutcome::Updated === $result->outcome) {
                $journal->announce($row->cells);
            }

            $connection?->commit();
            $result = $result->withCreations($lookup->commit())->withKept($journal->kept())->withRemarks($this->ignoredCode($row, $mapping), $notes);
        } catch (Refusal $refusal) {
            $this->abandon($connection, $lookup);

            return new RowResult($row->lineNumber, RowOutcome::Failed, $reference, $refusal->report);
        } catch (\Throwable $failure) {
            $this->abandon($connection, $lookup);
            Tlog::getInstance()->error(\sprintf('Catalog import, line %d: %s: %s', $row->lineNumber, $failure::class, $failure->getMessage()));

            return new RowResult($row->lineNumber, RowOutcome::Failed, $reference, new ReportMessage('The line could not be saved: %reason', ['%reason' => $this->reasonOf($failure)]));
        }

        return $result;
    }

    private function abandon(?object $connection, CatalogLookup $lookup): void
    {
        if (null !== $connection && $connection->inTransaction()) {
            $connection->rollBack();
        }

        $lookup->rollback();
    }

    private function apply(SourceRow $row, ImportMapping $mapping, ImportOptions $options, CatalogLookup $lookup, string $reference, array $numbers, Located $located, WriteJournal $journal): RowResult
    {
        $category = $this->resolveText($row, $mapping, CatalogField::Category, $lookup->category(...));
        $brand = $this->resolveText($row, $mapping, CatalogField::Brand, $lookup->brand(...));
        $template = $this->resolveText($row, $mapping, CatalogField::Template, $lookup->template(...));
        $features = $this->resolveFeatures($row, $mapping, $options, $lookup);
        $combination = $this->resolveCombination($row, $mapping, $options, $lookup);
        $warnings = $this->ignoredColumns($row, $mapping, $options);
        $combinations = SaleElementLocator::describesCombinations($mapping);
        $product = $located->product;
        $saleElement = $located->saleElement;
        $createsProduct = null === $product;
        $created = $createsProduct || (null === $saleElement && $combinations);

        if (!$createsProduct && null === $saleElement && $combinations) {
            $this->assertCombinationIsFree($product, $combination);
            $this->assertCombinationCanBeAdded($product, $combination);
        }

        // A sale element that exists keeps its combination: a value only its line names is never created.
        if ($created) {
            $combination = array_map(static fn (CombinationValue $value): CombinationValue => new CombinationValue($value->name, $lookup->materialize($value->attribute), $lookup->materialize($value->value), $value->title), $combination);
        }

        if ($options->dryRun && $createsProduct) {
            $this->settle($lookup, $category, $brand, $template, $features);

            return new RowResult($row->lineNumber, RowOutcome::Created, $reference, null, $warnings);
        }

        if ($options->dryRun && $created) {
            // A combination added to a product that exists: the fields of the product go by the listeners as in a real import.
            $journal->bindProduct($product->getId(), true, false);
            $this->update($product, null, null, $row, $mapping, $options, $lookup, $numbers, $category, $brand, $template, $features, $combination, $warnings, $journal, true);

            return new RowResult($row->lineNumber, RowOutcome::Created, $reference, null, [...$warnings, ...$journal->warnings()]);
        }

        if ($createsProduct) {
            $category = $lookup->materialize($category);
            $template = null === $template ? null : $lookup->materialize($template);
            [$creationLocale, $creationTitle] = $this->creationTitle($row, $mapping, $options) ?? [$options->locale, ''];
            $product = ProductQuery::create()->findPk($this->products->createWithPSE(new ProductWithPSECreateDTO(
                ref: SaleElementLocator::parentReference($mapping, $row->cells, $reference),
                title: $creationTitle,
                locale: $creationLocale,
                defaultCategoryId: (int) $category->id,
                price: (float) $numbers['price'],
                currencyId: $options->currencyId,
                templateId: $template?->id,
            ))->getId());
            $journal->bindProduct($product->getId(), false, true);
            $journal->wrote('title', null, $creationLocale);
            $journal->wrote('price');
            $journal->wrote('category');
            null === $template || $journal->wrote('template');
        } else {
            $journal->bindProduct($product->getId(), true, false);
        }

        if (null === $saleElement && $combinations) {
            $saleElement = ProductSaleElementsQuery::create()->findPk($this->saleElements->create($product->getId(), new PSECreateDTO(
                $options->currencyId,
                array_map(static fn (CombinationValue $value): int => (int) $value->value->id, $combination),
            ))->getId());
            $journal->bindSaleElement($saleElement->getId(), false);
            $journal->wrote('price');
        } elseif (null !== $saleElement) {
            $journal->bindSaleElement($saleElement->getId(), true);

            if ([] !== $combination && !$this->holdsTheCombination($saleElement, $combination)) {
                $warnings[] = new ReportMessage('The combination of the sale element "%reference" was kept: it differs from the file', ['%reference' => $reference]);
            }
        }

        $changed = $this->update($product, $saleElement, $combinations ? $reference : null, $row, $mapping, $options, $lookup, $numbers, $category, $brand, $template, $features, $combination, $warnings, $journal);

        if (!$options->dryRun && !$journal->hasSaleElement()) {
            $journal->bindDefaultSaleElement((int) ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(true)->findOne()?->getId());
        }

        $outcome = $created ? RowOutcome::Created : ($changed ? RowOutcome::Updated : RowOutcome::Unchanged);

        return new RowResult($row->lineNumber, $outcome, $reference, null, [...$warnings, ...$journal->warnings()]);
    }

    /**
     * @param string|null $saleElementReference the reference to give the sale element, null to leave it as it is
     * @param bool        $productOnly          leave the sale element alone: the simulation of a combination that does not exist yet
     */
    private function update(Product $product, ?ProductSaleElements $saleElement, ?string $saleElementReference, SourceRow $row, ImportMapping $mapping, ImportOptions $options, CatalogLookup $lookup, array $numbers, ?Resolved $category, ?Resolved $brand, ?Resolved $template, array $features, array $combination, array &$warnings, WriteJournal $journal, bool $productOnly = false): bool
    {
        $write = !$options->dryRun;
        $product->setLocale($options->locale);
        $changed = false;

        $storedTitle = (string) $product->getTitle();
        $title = $this->localized($row, $mapping, $options, CatalogField::Title, $options->locale) ?? $storedTitle;
        $chapo = $this->htmlOrStored($this->html($row, $mapping, $options, CatalogField::Chapo, $options->locale), $product->getChapo());
        $description = $this->htmlOrStored($this->html($row, $mapping, $options, CatalogField::Description, $options->locale), $product->getDescription());

        if ($title !== $storedTitle && !$journal->allows('title', null, $options->locale, $product->getTitle(), $title)) {
            $title = $storedTitle;
        }

        if ($chapo !== $product->getChapo() && !$journal->allows('chapo', null, $options->locale, $product->getChapo(), $chapo)) {
            $chapo = $product->getChapo();
        }

        if ($description !== $product->getDescription() && !$journal->allows('description', null, $options->locale, $product->getDescription(), $description)) {
            $description = $product->getDescription();
        }

        $brandId = $product->getBrandId();
        $brandChanged = null !== $brand && ($brand->planned || $brand->id !== $brandId);

        if ($brandChanged && $journal->allows('brand', null, null, StoredValues::identifier($brandId), StoredValues::identifier($brand->id), false, $brand->planned)) {
            $brandId = $lookup->materialize($brand)->id;
        } else {
            $brandChanged = false;
        }

        $categoryId = $product->getDefaultCategoryId();
        $categoryChanged = null !== $category && ($category->planned || $category->id !== $categoryId);

        if ($categoryChanged && $journal->allows('category', null, null, StoredValues::identifier($categoryId), StoredValues::identifier($category->id), false, $category->planned)) {
            $categoryId = $lookup->materialize($category)->id;
        } else {
            $categoryChanged = false;
        }

        $writeLocale = $options->locale;

        if ('' === $title) {
            // A product created from a title in another language has none in the default one: never write a title-less row there.
            if ($chapo !== $product->getChapo() || $description !== $product->getDescription()) {
                $warnings[] = new ReportMessage('The texts in the default language were not written: the product has no title in it');
            }

            $chapo = $product->getChapo();
            $description = $product->getDescription();
            $writeLocale = $this->languageWithATitle($product, $mapping, $options);
            $product->setLocale($options->locale);
        }

        $titleChanged = $title !== $storedTitle;
        $chapoChanged = $chapo !== $product->getChapo();
        $descriptionChanged = $description !== $product->getDescription();

        if (null === $writeLocale && ($brandChanged || $categoryChanged)) {
            $warnings[] = new ReportMessage('The brand and the category were not written: the product has no title in any language');
        }

        if (null !== $writeLocale && ($titleChanged || $chapoChanged || $descriptionChanged || $brandChanged || $categoryChanged)) {
            $changed = true;

            if ($write) {
                if ($writeLocale !== $options->locale) {
                    $product->setLocale($writeLocale);
                    $title = (string) $product->getTitle();
                    $chapo = $product->getChapo();
                    $description = $product->getDescription();
                }

                $this->products->update($product->getId(), new ProductUpdateDTO(
                    ref: $product->getRef(),
                    title: $title,
                    locale: $writeLocale,
                    defaultCategoryId: (int) $categoryId,
                    visible: (bool) $product->getVisible(),
                    virtual: (bool) $product->getVirtual(),
                    chapo: $chapo,
                    description: $description,
                    postscriptum: $product->getPostscriptum(),
                    brandId: $brandId,
                ));

                $product->setLocale($options->locale);

                foreach (['title' => $titleChanged, 'chapo' => $chapoChanged, 'description' => $descriptionChanged, 'brand' => $brandChanged, 'category' => $categoryChanged] as $field => $wasWritten) {
                    !$wasWritten || $journal->wrote($field, null, \in_array($field, ['title', 'chapo', 'description'], true) ? $options->locale : null);
                }
            }
        }

        foreach ($this->textLocales($mapping, $options, [CatalogField::Title, CatalogField::Chapo, CatalogField::Description]) as $locale) {
            if ($locale !== $options->locale && $this->updateTranslation($product, $locale, $row, $mapping, $options, (int) $categoryId, $brandId, $write, $journal)) {
                $changed = true;
            }
        }

        foreach ($this->textLocales($mapping, $options, [CatalogField::MetaTitle, CatalogField::MetaDescription, CatalogField::MetaKeywords]) as $locale) {
            if ($this->updateSeo($product, $locale, $row, $mapping, $options, $write, $journal)) {
                $changed = true;
            }
        }

        $templateId = $product->getTemplateId();

        if (null !== $template) {
            if (null === $templateId) {
                if ($journal->allows('template', null, null, null, StoredValues::identifier($template->id), false, $template->planned)) {
                    $changed = true;
                    $template = $lookup->materialize($template);

                    if ($write) {
                        $this->products->setTemplate($product->getId(), $template->id, $options->currencyId);
                        $templateId = $template->id;
                        $journal->wrote('template');
                    }
                }
            } elseif ($template->planned || $template->id !== $templateId) {
                $warnings[] = new ReportMessage('The template of the product was kept: it already has another one');
            }
        }

        if ($write && null !== $templateId) {
            foreach ($combination as $value) {
                null === $value->attribute->id || $lookup->linkAttributeToTemplate($templateId, $value->attribute->id);
            }
        }

        if (!$productOnly && $this->updateSaleElement($product, $saleElement, $saleElementReference, $options, $row, $mapping, $numbers, $combination, $write, $journal)) {
            $changed = true;
        }

        if ($this->updateFeatures($product, $options, $lookup, $features, $templateId, $write, $journal)) {
            $changed = true;
        }

        return $changed;
    }

    /**
     * The title, the short and the long description of a language that is not the default one.
     */
    private function updateTranslation(Product $product, string $locale, SourceRow $row, ImportMapping $mapping, ImportOptions $options, int $categoryId, ?int $brandId, bool $write, WriteJournal $journal): bool
    {
        $title = $this->localized($row, $mapping, $options, CatalogField::Title, $locale);
        $chapo = $this->html($row, $mapping, $options, CatalogField::Chapo, $locale);
        $description = $this->html($row, $mapping, $options, CatalogField::Description, $locale);

        if (null === $title && null === $chapo && null === $description) {
            return false;
        }

        $stored = ProductI18nQuery::create()->filterById($product->getId())->filterByLocale($locale)->findOne();
        $newTitle = $title ?? (string) $stored?->getTitle();
        $newChapo = $this->htmlOrStored($chapo, $stored?->getChapo());
        $newDescription = $this->htmlOrStored($description, $stored?->getDescription());
        $written = [];

        if ($newTitle !== (string) $stored?->getTitle()) {
            if ($journal->allows('title', null, $locale, $stored?->getTitle(), $newTitle)) {
                $written[] = 'title';
            } else {
                $newTitle = (string) $stored?->getTitle();
            }
        }

        if ($newChapo !== $stored?->getChapo()) {
            if ($journal->allows('chapo', null, $locale, $stored?->getChapo(), $newChapo)) {
                $written[] = 'chapo';
            } else {
                $newChapo = $stored?->getChapo();
            }
        }

        if ($newDescription !== $stored?->getDescription()) {
            if ($journal->allows('description', null, $locale, $stored?->getDescription(), $newDescription)) {
                $written[] = 'description';
            } else {
                $newDescription = $stored?->getDescription();
            }
        }

        if ([] === $written) {
            return false;
        }

        if ($write) {
            $this->products->update($product->getId(), new ProductUpdateDTO(
                ref: $product->getRef(),
                title: $newTitle,
                locale: $locale,
                defaultCategoryId: $categoryId,
                visible: (bool) $product->getVisible(),
                virtual: (bool) $product->getVirtual(),
                chapo: $newChapo,
                description: $newDescription,
                postscriptum: $stored?->getPostscriptum(),
                brandId: $brandId,
            ));

            foreach ($written as $field) {
                $journal->wrote($field, null, $locale);
            }
        }

        return true;
    }

    /**
     * The fields of the search engine of a language, each one kept when the cell is empty.
     */
    private function updateSeo(Product $product, string $locale, SourceRow $row, ImportMapping $mapping, ImportOptions $options, bool $write, WriteJournal $journal): bool
    {
        $title = $this->localized($row, $mapping, $options, CatalogField::MetaTitle, $locale);
        $description = $this->localized($row, $mapping, $options, CatalogField::MetaDescription, $locale);
        $keywords = $this->localized($row, $mapping, $options, CatalogField::MetaKeywords, $locale);

        if (null === $title && null === $description && null === $keywords) {
            return false;
        }

        $stored = ProductI18nQuery::create()->filterById($product->getId())->filterByLocale($locale)->findOne();
        $newTitle = $title ?? $stored?->getMetaTitle();
        $newDescription = $description ?? $stored?->getMetaDescription();
        $newKeywords = $keywords ?? $stored?->getMetaKeywords();
        $written = [];

        if ($newTitle !== $stored?->getMetaTitle()) {
            if ($journal->allows('meta_title', null, $locale, $stored?->getMetaTitle(), $newTitle)) {
                $written[] = 'meta_title';
            } else {
                $newTitle = $stored?->getMetaTitle();
            }
        }

        if ($newDescription !== $stored?->getMetaDescription()) {
            if ($journal->allows('meta_description', null, $locale, $stored?->getMetaDescription(), $newDescription)) {
                $written[] = 'meta_description';
            } else {
                $newDescription = $stored?->getMetaDescription();
            }
        }

        if ($newKeywords !== $stored?->getMetaKeywords()) {
            if ($journal->allows('meta_keywords', null, $locale, $stored?->getMetaKeywords(), $newKeywords)) {
                $written[] = 'meta_keywords';
            } else {
                $newKeywords = $stored?->getMetaKeywords();
            }
        }

        if ([] === $written) {
            return false;
        }

        if ($write) {
            $this->products->updateSeo($product->getId(), new ProductSeoDTO($locale, $product->getRewrittenUrl($locale), $newTitle, $newDescription, $newKeywords));

            foreach ($written as $field) {
                $journal->wrote($field, null, $locale);
            }
        }

        return true;
    }

    private function updateSaleElement(Product $product, ?ProductSaleElements $saleElement, ?string $reference, ImportOptions $options, SourceRow $row, ImportMapping $mapping, array $numbers, array $combination, bool $write, WriteJournal $journal): bool
    {
        $ean = $this->ean($row, $mapping);
        $becomesDefault = null !== $saleElement && $this->outranksTheDefault($product, $saleElement, $mapping, $options, $combination);
        $renamed = null !== $reference && null !== $saleElement && $saleElement->getRef() !== $reference;

        if (null === $numbers['price'] && null === $numbers['promoPrice'] && null === $numbers['weight'] && null === $numbers['stock'] && null === $ean && !$becomesDefault && !$renamed) {
            return false;
        }

        $saleElement ??= ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(true)->findOne();

        if (null === $saleElement) {
            throw new Refusal(new ReportMessage('The product has no default sale element'));
        }

        $journal->hasSaleElement() || $journal->bindDefaultSaleElement($saleElement->getId());

        $currentPrice = ProductPriceQuery::create()->filterByProductSaleElementsId($saleElement->getId())->filterByCurrencyId($options->currencyId)->findOne();
        $price = $numbers['price'] ?? (float) $currentPrice?->getPrice();
        $promoPrice = $numbers['promoPrice'] ?? (float) $currentPrice?->getPromoPrice();
        $weight = $numbers['weight'] ?? (float) $saleElement->getWeight();
        $stock = $numbers['stock'] ?? (float) $saleElement->getQuantity();
        $ean = null === $ean ? $saleElement->getEanCode() : Gtin::normalize($ean);
        $promoRefused = false;

        // Each field the file changes goes by the listeners first: a refused one keeps the stored value.
        if (null !== $currentPrice && $this->refuses($journal, 'price', $numbers['price'], $currentPrice->getPrice())) {
            $price = (float) $currentPrice->getPrice();
        }

        if (null !== $currentPrice && $this->refuses($journal, 'promo_price', $numbers['promoPrice'], $currentPrice->getPromoPrice())) {
            $promoPrice = (float) $currentPrice->getPromoPrice();
            $promoRefused = true;
        }

        if ($this->refuses($journal, 'weight', $numbers['weight'], $saleElement->getWeight())) {
            $weight = (float) $saleElement->getWeight();
        }

        if ($this->refuses($journal, 'stock', $numbers['stock'], $saleElement->getQuantity())) {
            $stock = (float) $saleElement->getQuantity();
        }

        if ($ean !== $saleElement->getEanCode() && !$journal->allows('ean', null, null, $saleElement->getEanCode(), $ean, true)) {
            $ean = $saleElement->getEanCode();
        }

        $onSale = null === $numbers['promoPrice'] || $promoRefused ? (bool) $saleElement->getPromo() : $numbers['promoPrice'] > 0;

        $priceChanged = null === $currentPrice || !$this->same($price, (float) $currentPrice->getPrice());
        $promoChanged = null !== $currentPrice && !$this->same($promoPrice, (float) $currentPrice->getPromoPrice());
        $weightChanged = !$this->same($weight, (float) $saleElement->getWeight());
        $stockChanged = !$this->same($stock, (float) $saleElement->getQuantity());
        $eanChanged = $ean !== $saleElement->getEanCode();

        $changed = $priceChanged
            || $promoChanged
            || $onSale !== (bool) $saleElement->getPromo()
            || $weightChanged
            || $stockChanged
            || $eanChanged
            || $becomesDefault
            || $renamed;

        if ($changed && $write) {
            $this->saleElements->update($product->getId(), $saleElement->getId(), new PSEUpdateDTO(
                reference: $reference ?? $saleElement->getRef(),
                price: $price,
                currencyId: $options->currencyId,
                weight: $weight,
                quantity: $stock,
                salePrice: $promoPrice,
                onSale: $onSale,
                isNew: (bool) $saleElement->getNewness(),
                isDefault: (bool) $saleElement->getIsDefault() || $becomesDefault,
                eanCode: $ean,
                taxRuleId: (int) ProductQuery::create()->findPk($product->getId())->getTaxRuleId(),
            ));

            foreach (['price' => $priceChanged, 'promo_price' => $promoChanged, 'weight' => $weightChanged, 'stock' => $stockChanged, 'ean' => $eanChanged] as $field => $wasWritten) {
                !$wasWritten || $journal->wrote($field);
            }
        }

        return $changed;
    }

    /**
     * Whether the listeners refuse the new value of a number the file gives: only a value that differs from the stored one is put to them.
     */
    private function refuses(WriteJournal $journal, string $field, ?float $wanted, float|string|null $stored): bool
    {
        return null !== $wanted && !$this->same($wanted, (float) $stored) && !$journal->allows($field, null, null, StoredValues::number($stored), StoredValues::number($wanted), true);
    }

    /**
     * Whether the sale element has a value of the default attribute that comes before the one of
     * the sale element that is the default now.
     *
     * @param list<CombinationValue> $combination
     */
    private function outranksTheDefault(Product $product, ProductSaleElements $saleElement, ImportMapping $mapping, ImportOptions $options, array $combination): bool
    {
        $rule = $mapping->defaultCombination;

        if (null === $rule || $saleElement->getIsDefault()) {
            return false;
        }

        foreach ($combination as $value) {
            if (mb_strtolower($value->name) !== mb_strtolower($rule->attribute)) {
                continue;
            }

            $current = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(true)->filterById($saleElement->getId(), Criteria::NOT_EQUAL)->findOne();
            $currentRank = \count($rule->preferred);

            if (null === $current) {
                return true;
            }

            if (!$value->attribute->planned) {
                $held = AttributeCombinationQuery::create()->filterByProductSaleElementsId($current->getId())->filterByAttributeId($value->attribute->id)->findOne();
                $title = null === $held ? null : AttributeAvI18nQuery::create()->filterById($held->getAttributeAvId())->filterByLocale($options->locale)->findOne()?->getTitle();
                $currentRank = null === $title ? $currentRank : $rule->rankOf($title);
            }

            return $rule->rankOf($value->title) < $currentRank;
        }

        return false;
    }

    private function updateFeatures(Product $product, ImportOptions $options, CatalogLookup $lookup, array $features, ?int $templateId, bool $write, WriteJournal $journal): bool
    {
        $changed = false;

        foreach ($features as [$feature, $values, $locale, $name, $titles]) {
            $planned = $feature->planned || [] !== array_filter($values, static fn (Resolved $value): bool => $value->planned);
            $held = $feature->planned
                ? []
                : FeatureProductQuery::create()->filterByProductId($product->getId())->filterByFeatureId($feature->id)->find()->toKeyValue('Id', 'FeatureAvId');
            $heldIds = array_map('intval', array_values($held));
            $wantedIds = array_values(array_unique(array_map(static fn (Resolved $value): int => (int) $value->id, $values)));
            sort($heldIds);
            sort($wantedIds);

            if (!$planned && $heldIds === $wantedIds) {
                continue;
            }

            $featureLocale = $locale ?? $options->locale;
            $stored = $feature->planned ? null : $this->stored->feature($product->getId(), (int) $feature->id, $featureLocale);

            if (!$journal->allows('feature', $name, $featureLocale, $stored, StoredValues::joined($titles))) {
                continue;
            }

            $changed = true;
            $feature = $lookup->materialize($feature);
            $values = array_map($lookup->materialize(...), $values);

            if (!$write) {
                continue;
            }

            if (null !== $templateId) {
                $lookup->linkFeatureToTemplate($templateId, $feature->id);
            }

            if ([] !== $held) {
                $this->products->deleteFeatureValue($product->getId(), $feature->id);
            }

            foreach ($values as $value) {
                $this->products->setFeatureValue($product->getId(), new ProductFeatureDTO($feature->id, $value->id, false, $featureLocale));
            }

            $journal->wrote('feature', $name, $featureLocale, $feature->id);
        }

        return $changed;
    }

    private function assertCreatable(SourceRow $row, ImportMapping $mapping, ImportOptions $options, array $numbers, bool $productExists): void
    {
        $missing = [];

        if (!$productExists) {
            if (null === $this->creationTitle($row, $mapping, $options)) {
                $missing[] = CatalogField::Title->value;
            }

            if (null === $this->text($row, $mapping, CatalogField::Category)) {
                $missing[] = CatalogField::Category->value;
            }
        }

        if (null === $numbers['price']) {
            $missing[] = CatalogField::Price->value;
        }

        if ([] !== $missing) {
            throw new Refusal(new ReportMessage($productExists ? 'A combination to create needs a value in: %fields' : 'A product to create needs a value in: %fields', ['%fields' => implode(', ', $missing)]));
        }
    }

    private function assertUpdatable(Located $located, bool $combinations, array $numbers, SourceRow $row, ImportMapping $mapping): void
    {
        if ($combinations || null !== $located->saleElement) {
            return;
        }

        $touchesTheSaleElement = null !== $numbers['price'] || null !== $numbers['promoPrice'] || null !== $numbers['weight'] || null !== $numbers['stock'] || null !== $this->ean($row, $mapping);

        if ($touchesTheSaleElement && ProductSaleElementsQuery::create()->filterByProductId($located->product->getId())->count() > 1) {
            throw new Refusal(new ReportMessage('The product has combinations: give the reference of each one in the file'));
        }
    }

    /**
     * @param list<CombinationValue> $combination
     */
    private function assertCombinationIsFree(Product $product, array $combination): void
    {
        $wanted = $this->combinationOf($combination);

        if ([] === $wanted) {
            return;
        }

        foreach (ProductSaleElementsQuery::create()->filterByProductId($product->getId())->find() as $other) {
            if ($this->storedCombinationOf($other) === $wanted) {
                throw new Refusal(new ReportMessage('The product already has a combination with these values, under the reference "%reference"', ['%reference' => (string) $other->getRef()]));
            }
        }
    }

    /**
     * The core hands a new combination the sale element that has none, whatever it is called: a row
     * never takes over the one a product holds under another reference, and a product that has
     * combinations takes no sale element that names none.
     *
     * @param list<CombinationValue> $combination
     */
    private function assertCombinationCanBeAdded(Product $product, array $combination): void
    {
        $others = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->find();

        foreach ($others as $other) {
            if ([] === $this->storedCombinationOf($other)) {
                throw new Refusal(new ReportMessage('The product already has a sale element without combination, under the reference "%reference": a new combination would take it over', ['%reference' => (string) $other->getRef()]));
            }
        }

        if ([] === $combination && $others->count() > 0) {
            throw new Refusal(new ReportMessage('The line gives no value for the combination, and the product already has combinations'));
        }
    }

    /**
     * Creates what a created product will hold, for a simulation that reports it.
     *
     * @param list<array{0: Resolved, 1: list<Resolved>, 2: ?string, 3: string, 4: list<string>}> $features
     */
    private function settle(CatalogLookup $lookup, ?Resolved $category, ?Resolved $brand, ?Resolved $template, array $features): void
    {
        foreach ([$category, $template, $brand] as $resolved) {
            null === $resolved || $lookup->materialize($resolved);
        }

        foreach ($features as [$feature, $values]) {
            $lookup->materialize($feature);

            foreach ($values as $value) {
                $lookup->materialize($value);
            }
        }
    }

    /**
     * @param list<CombinationValue> $combination
     */
    private function holdsTheCombination(ProductSaleElements $saleElement, array $combination): bool
    {
        $stored = $this->storedCombinationOf($saleElement);

        foreach ($combination as $value) {
            if (!$value->exists() || ($stored[$value->attribute->id] ?? null) !== $value->value->id) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<CombinationValue> $combination
     *
     * @return array<int, int> the value of each attribute, empty when one of them does not exist yet
     */
    private function combinationOf(array $combination): array
    {
        $values = [];

        foreach ($combination as $value) {
            if (!$value->exists()) {
                return [];
            }

            $values[(int) $value->attribute->id] = (int) $value->value->id;
        }

        ksort($values);

        return $values;
    }

    /**
     * @return array<int, int>
     */
    private function storedCombinationOf(ProductSaleElements $saleElement): array
    {
        $values = [];

        foreach (AttributeCombinationQuery::create()->filterByProductSaleElementsId($saleElement->getId())->find() as $held) {
            $values[(int) $held->getAttributeId()] = (int) $held->getAttributeAvId();
        }

        ksort($values);

        return $values;
    }

    private function reasonOf(\Throwable $failure): string
    {
        return mb_substr((string) preg_replace('/\s+/', ' ', $failure->getMessage()), 0, self::MAX_REASON_LENGTH);
    }

    private function assertLengths(SourceRow $row, ImportMapping $mapping): void
    {
        $checked = [];

        foreach ($mapping->targets as $header => $target) {
            if (\in_array($target->field, self::BOUNDED_FIELDS, true) || CatalogField::Attribute === $target->field) {
                $checked[(string) $header] = trim($row->cells[$header] ?? '');
            }
        }

        $this->assertShortEnough($checked);

        foreach (CategoryPath::split((string) $this->text($row, $mapping, CatalogField::Category)) as $level) {
            $this->assertShortEnough([(string) $mapping->headerFor(CatalogField::Category) => $level]);
        }

        foreach (array_keys($mapping->featureHeaders()) as $header) {
            foreach ($this->featureTitles($row, (string) $header) as $title) {
                $this->assertShortEnough([$header => $title]);
            }
        }
    }

    private function assertShortEnough(array $valuesByColumn): void
    {
        foreach ($valuesByColumn as $column => $value) {
            if (null !== $value && mb_strlen($value) > self::MAX_NAME_LENGTH) {
                throw new Refusal(new ReportMessage('The column "%column" holds more than %max characters', ['%column' => (string) $column, '%max' => self::MAX_NAME_LENGTH]));
            }
        }
    }

    /**
     * The barcode of the row. A code that is not an EAN or a GTIN reads as an empty cell: it is never
     * written, and the stored one stays.
     */
    private function ean(SourceRow $row, ImportMapping $mapping): ?string
    {
        $ean = $this->text($row, $mapping, CatalogField::Ean);

        return null === $ean || $this->isGtin($ean) ? $ean : null;
    }

    /**
     * @return list<ReportMessage>
     */
    private function ignoredCode(SourceRow $row, ImportMapping $mapping): array
    {
        $ean = $this->text($row, $mapping, CatalogField::Ean);

        if (null === $ean || $this->isGtin($ean)) {
            return [];
        }

        return [new ReportMessage('The code "%ean" of the column "%column" is not a valid EAN or GTIN: the line is imported without it', ['%ean' => mb_substr($ean, 0, self::MAX_QUOTED_CODE_LENGTH), '%column' => (string) $mapping->headerFor(CatalogField::Ean)])];
    }

    private function isGtin(string $code): bool
    {
        return '' !== Gtin::normalize($code) && null === Gtin::violationOfTypedCode($code);
    }

    /**
     * @param list<ReportMessage> $notes filled with what was read in a way the file does not spell out
     */
    private function readNumbers(SourceRow $row, ImportMapping $mapping, ImportOptions $options, array &$notes): array
    {
        $numbers = [];

        foreach (['price' => CatalogField::Price, 'promoPrice' => CatalogField::PromoPrice, 'weight' => CatalogField::Weight, 'stock' => CatalogField::Stock] as $name => $field) {
            $raw = $this->text($row, $mapping, $field);

            if (null === $raw) {
                $numbers[$name] = null;

                continue;
            }

            // Suppliers write a stock they do not count beyond a point as "15+": only a stock reads that way.
            $minimum = CatalogField::Stock === $field ? $this->numbers->minimumOf($raw) : null;

            try {
                $numbers[$name] = (float) $this->parsed($minimum ?? $raw, $options);
            } catch (InvalidNumberException $invalid) {
                throw new Refusal(new ReportMessage($invalid->getMessage(), ['%value' => $raw, '%column' => (string) $mapping->headerFor($field)] + $invalid->parameters));
            }

            if (null !== $minimum) {
                $notes[] = new ReportMessage('The value "%value" of the column "%column" is read as %number', ['%value' => $raw, '%column' => (string) $mapping->headerFor($field), '%number' => (string) StoredValues::number($numbers[$name])]);
            }

            if ($numbers[$name] < 0 && \in_array($field, [CatalogField::Price, CatalogField::PromoPrice, CatalogField::Weight], true)) {
                throw new Refusal(new ReportMessage('The column "%column" cannot hold a negative number', ['%column' => (string) $mapping->headerFor($field)]));
            }
        }

        return $numbers;
    }

    private function resolveText(SourceRow $row, ImportMapping $mapping, CatalogField $field, \Closure $resolve): ?Resolved
    {
        $text = $this->text($row, $mapping, $field);

        return null === $text ? null : $resolve($text);
    }

    private function resolveFeatures(SourceRow $row, ImportMapping $mapping, ImportOptions $options, CatalogLookup $lookup): array
    {
        $features = [];

        foreach ($this->drivingColumns($mapping, $options, CatalogField::Feature) as ['header' => $header, 'name' => $name, 'locale' => $locale]) {
            $titles = $this->featureTitles($row, $header);

            if ([] === $titles) {
                continue;
            }

            $feature = $lookup->feature($name, $locale);
            $features[] = [$feature, array_map(static fn (string $title): Resolved => $lookup->featureValue($name, $feature, $title, $locale), $titles), $locale, $name, $titles];
        }

        return $features;
    }

    /**
     * @return list<CombinationValue>
     */
    private function resolveCombination(SourceRow $row, ImportMapping $mapping, ImportOptions $options, CatalogLookup $lookup): array
    {
        $combination = [];

        foreach ($this->drivingColumns($mapping, $options, CatalogField::Attribute) as ['header' => $header, 'name' => $name, 'locale' => $locale]) {
            $title = trim($row->cells[$header] ?? '');

            if ('' === $title) {
                continue;
            }

            $attribute = $lookup->attribute($name, $locale, true);
            $combination[] = new CombinationValue($name, $attribute, $lookup->attributeValue($name, $attribute, $title, $locale, true), $title);
        }

        return $combination;
    }

    /**
     * The columns that name the features, or the attributes, of a row: one per name, the one in the
     * default language when there is one. A value is a single thing in the catalog, so the same
     * value written in another language does not name another one.
     *
     * @return list<array{header: string, name: string, locale: string|null}>
     */
    private function drivingColumns(ImportMapping $mapping, ImportOptions $options, CatalogField $field): array
    {
        $driving = [];

        foreach ($mapping->targets as $header => $target) {
            if ($target->field !== $field) {
                continue;
            }

            $key = mb_strtolower((string) $target->name);
            $isDefault = null === $target->locale || $options->locale === $target->locale;

            if (!isset($driving[$key]) || ($isDefault && !$this->isInDefaultLanguage($driving[$key]['locale'], $options))) {
                $driving[$key] = ['header' => (string) $header, 'name' => (string) $target->name, 'locale' => $isDefault ? null : $target->locale];
            }
        }

        return array_values($driving);
    }

    private function isInDefaultLanguage(?string $locale, ImportOptions $options): bool
    {
        return null === $locale || $options->locale === $locale;
    }

    /**
     * @return list<ReportMessage>
     */
    private function ignoredColumns(SourceRow $row, ImportMapping $mapping, ImportOptions $options): array
    {
        $warnings = [];

        foreach ([CatalogField::Feature, CatalogField::Attribute] as $field) {
            $driving = array_column($this->drivingColumns($mapping, $options, $field), 'header');

            foreach ($mapping->targets as $header => $target) {
                if ($target->field === $field && !\in_array((string) $header, $driving, true) && '' !== trim($row->cells[$header] ?? '')) {
                    $warnings[] = new ReportMessage('The column "%column" is not read: the values of "%name" are read from the column in the default language', ['%column' => (string) $header, '%name' => (string) $target->name]);
                }
            }
        }

        return $warnings;
    }

    /**
     * @return list<string>
     */
    private function featureTitles(SourceRow $row, string $header): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode('|', $row->cells[$header] ?? '')), static fn (string $title): bool => '' !== $title)));
    }

    private function htmlOrStored(?string $cleaned, ?string $stored): ?string
    {
        return null === $cleaned || (null !== $stored && trim($this->htmlCleaner->clean($stored)) === $cleaned) ? $stored : $cleaned;
    }

    private function html(SourceRow $row, ImportMapping $mapping, ImportOptions $options, CatalogField $field, string $locale): ?string
    {
        $text = $this->localized($row, $mapping, $options, $field, $locale);

        if (null === $text) {
            return null;
        }

        $clean = trim($this->htmlCleaner->clean($text));

        return '' === $clean ? null : $clean;
    }

    /**
     * The languages a group of text fields is mapped in, the default one first.
     *
     * @param list<CatalogField> $fields
     *
     * @return list<string>
     */
    private function textLocales(ImportMapping $mapping, ImportOptions $options, array $fields): array
    {
        $locales = [$options->locale];

        foreach ($fields as $field) {
            foreach ($mapping->localesOf($field) as $locale) {
                $locale ??= $options->locale;

                if (!\in_array($locale, $locales, true)) {
                    $locales[] = $locale;
                }
            }
        }

        return $locales;
    }

    /**
     * The language a brand or a category change is written in when the product has no title in the default language:
     * the first language of the file in which it has a title, otherwise the first language it has a title in. Null when it has none.
     */
    private function languageWithATitle(Product $product, ImportMapping $mapping, ImportOptions $options): ?string
    {
        foreach ($this->textLocales($mapping, $options, [CatalogField::Title]) as $locale) {
            $product->setLocale($locale);

            if ('' !== (string) $product->getTitle()) {
                return $locale;
            }
        }

        foreach (ProductI18nQuery::create()->filterById($product->getId())->orderByLocale()->find() as $translation) {
            if ('' !== (string) $translation->getTitle()) {
                $product->setLocale($translation->getLocale());

                return $translation->getLocale();
            }
        }

        return null;
    }

    /**
     * The language and the text a product is created with: the title in the default language when the row has one,
     * otherwise the title of the first other language the file maps and the row fills.
     *
     * @return array{string, string}|null
     */
    private function creationTitle(SourceRow $row, ImportMapping $mapping, ImportOptions $options): ?array
    {
        foreach ($this->textLocales($mapping, $options, [CatalogField::Title]) as $locale) {
            $title = $this->localized($row, $mapping, $options, CatalogField::Title, $locale);

            if (null !== $title) {
                return [$locale, $title];
            }
        }

        return null;
    }

    /**
     * The text of a field in a language: the default language reads the columns that name no language as well.
     */
    private function localized(SourceRow $row, ImportMapping $mapping, ImportOptions $options, CatalogField $field, string $locale): ?string
    {
        $headers = $locale === $options->locale
            ? [$mapping->headerFor($field), $mapping->headerFor($field, $locale)]
            : [$mapping->headerFor($field, $locale)];

        foreach ($headers as $header) {
            $value = null === $header ? '' : trim($row->cells[$header] ?? '');

            if ('' !== $value) {
                return $value;
            }
        }

        return null;
    }

    private function text(SourceRow $row, ImportMapping $mapping, CatalogField $field): ?string
    {
        $header = $mapping->headerFor($field);
        $value = null === $header ? '' : trim($row->cells[$header] ?? '');

        return '' === $value ? null : $value;
    }

    private function same(float $first, float $second): bool
    {
        return round($first, self::PRECISION) === round($second, self::PRECISION);
    }

    private function parsed(string $raw, ImportOptions $options): string
    {
        try {
            return $this->numbers->parse($raw, $options->decimalSeparator);
        } catch (InvalidNumberException $invalid) {
            if (!$options->guessWhenSeparatorRefuses) {
                throw $invalid;
            }

            return $this->numbers->parse($raw);
        }
    }
}
