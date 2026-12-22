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

use CsvImporter\Mapping\CategoryPath;
use CsvImporter\Report\Refusal;
use CsvImporter\Report\ReportMessage;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Attribute\AttributeAvCreateEvent;
use Thelia\Core\Event\Attribute\AttributeCreateEvent;
use Thelia\Core\Event\Feature\FeatureAvCreateEvent;
use Thelia\Core\Event\Feature\FeatureCreateEvent;
use Thelia\Core\Event\Template\TemplateAddAttributeEvent;
use Thelia\Core\Event\Template\TemplateAddFeatureEvent;
use Thelia\Core\Event\Template\TemplateCreateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Brand\BrandFacade;
use Thelia\Domain\Catalog\Brand\DTO\BrandCreateDTO;
use Thelia\Domain\Catalog\Category\CategoryFacade;
use Thelia\Domain\Catalog\Category\DTO\CategoryCreateDTO;
use Thelia\Model\AttributeAvQuery;
use Thelia\Model\AttributeQuery;
use Thelia\Model\AttributeTemplateQuery;
use Thelia\Model\BrandQuery;
use Thelia\Model\CategoryQuery;
use Thelia\Model\FeatureAvQuery;
use Thelia\Model\FeatureQuery;
use Thelia\Model\FeatureTemplateQuery;
use Thelia\Model\TemplateQuery;

#[Exclude]
final class CatalogLookup
{
    private array $known = [];
    private array $pending = [];
    private array $creations = [];

    /** @var array<string, array{kind: string, name: string, create: \Closure, parent: ?Resolved}> */
    private array $creators = [];

    public function __construct(
        private readonly CategoryFacade $categories,
        private readonly BrandFacade $brands,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly string $locale,
        private readonly bool $dryRun,
        private readonly bool $createMissing,
    ) {
    }

    public function category(string $path): Resolved
    {
        $current = new Resolved(0, false);
        $trail = [];

        foreach (CategoryPath::split($path) as $segment) {
            $trail[] = $segment;
            $parent = $current;
            $current = $this->resolve(
                'category',
                implode(' > ', $trail),
                implode(' > ', $trail),
                $parent->planned,
                fn (): ?int => CategoryQuery::create()
                    ->filterByParent((int) $parent->id)
                    ->useCategoryI18nQuery()->filterByLocale($this->locale)->filterByTitle($segment)->endUse()
                    ->findOne()?->getId(),
                fn (): int => $this->categories->create(new CategoryCreateDTO($segment, $this->locale, (int) $this->materialize($parent)->id, true))->getId(),
                true,
                $parent,
            );
        }

        if (0 === $current->id && !$current->planned) {
            throw new Refusal(new ReportMessage('The category "%category" is empty', ['%category' => $path]));
        }

        return $current;
    }

    public function brand(string $name): Resolved
    {
        return $this->resolve(
            'brand',
            $name,
            $name,
            false,
            fn (): ?int => BrandQuery::create()
                ->useBrandI18nQuery()->filterByLocale($this->locale)->filterByTitle($name)->endUse()
                ->findOne()?->getId(),
            fn (): int => $this->brands->create(new BrandCreateDTO($name, $this->locale, true))->getId(),
            true,
        );
    }

    public function template(string $name): Resolved
    {
        return $this->resolve(
            'template',
            $name,
            $name,
            false,
            fn (): ?int => TemplateQuery::create()
                ->useTemplateI18nQuery()->filterByLocale($this->locale)->filterByName($name)->endUse()
                ->findOne()?->getId(),
            function () use ($name): int {
                $event = (new TemplateCreateEvent())->setLocale($this->locale)->setTemplateName($name);
                $this->dispatcher->dispatch($event, TheliaEvents::TEMPLATE_CREATE);

                return $event->getTemplate()->getId();
            },
            true,
        );
    }

    /**
     * @param string|null $locale the language of the name, the one of the import when null
     */
    public function feature(string $name, ?string $locale = null): Resolved
    {
        $locale ??= $this->locale;

        return $this->resolve(
            'feature',
            $this->keyIn($locale, $name),
            $name,
            false,
            static fn (): ?int => FeatureQuery::create()
                ->useFeatureI18nQuery()->filterByLocale($locale)->filterByTitle($name)->endUse()
                ->findOne()?->getId(),
            function () use ($name, $locale): int {
                // The event adds the feature to every template unless it carries the integer zero.
                $event = (new FeatureCreateEvent())->setLocale($locale)->setTitle($name)->setAddToAllTemplates(0);
                $this->dispatcher->dispatch($event, TheliaEvents::FEATURE_CREATE);

                return $event->getFeature()->getId();
            },
            true,
        );
    }

    /**
     * @param string|null $locale the language of the value, the one of the import when null
     */
    public function featureValue(string $featureName, Resolved $feature, string $value, ?string $locale = null): Resolved
    {
        $locale ??= $this->locale;

        return $this->resolve(
            'feature value',
            $this->keyIn($locale, $featureName.' = '.$value),
            $featureName.' = '.$value,
            $feature->planned,
            static fn (): ?int => FeatureAvQuery::create()
                ->filterByFeatureId((int) $feature->id)
                ->useFeatureAvI18nQuery()->filterByLocale($locale)->filterByTitle($value)->endUse()
                ->findOne()?->getId(),
            function () use ($feature, $value, $locale): int {
                $event = (new FeatureAvCreateEvent())->setLocale($locale)->setTitle($value)->setFeatureId($this->materialize($feature)->id);
                $this->dispatcher->dispatch($event, TheliaEvents::FEATURE_AV_CREATE);

                return $event->getFeatureAv()->getId();
            },
            true,
            $feature,
        );
    }

    /**
     * @param string|null $locale the language of the name, the one of the import when null
     */
    public function attribute(string $name, ?string $locale = null, bool $deferred = false): Resolved
    {
        $locale ??= $this->locale;

        return $this->resolve(
            'attribute',
            $this->keyIn($locale, $name),
            $name,
            false,
            static fn (): ?int => AttributeQuery::create()
                ->useAttributeI18nQuery()->filterByLocale($locale)->filterByTitle($name)->endUse()
                ->findOne()?->getId(),
            function () use ($name, $locale): int {
                // The event adds the attribute to every template unless it carries the integer zero.
                $event = (new AttributeCreateEvent())->setLocale($locale)->setTitle($name)->setAddToAllTemplates(0);
                $this->dispatcher->dispatch($event, TheliaEvents::ATTRIBUTE_CREATE);

                return $event->getAttribute()->getId();
            },
            $deferred,
        );
    }

    /**
     * @param string|null $locale the language of the value, the one of the import when null
     */
    public function attributeValue(string $attributeName, Resolved $attribute, string $value, ?string $locale = null, bool $deferred = false): Resolved
    {
        $locale ??= $this->locale;

        return $this->resolve(
            'attribute value',
            $this->keyIn($locale, $attributeName.' = '.$value),
            $attributeName.' = '.$value,
            $attribute->planned,
            static fn (): ?int => AttributeAvQuery::create()
                ->filterByAttributeId((int) $attribute->id)
                ->useAttributeAvI18nQuery()->filterByLocale($locale)->filterByTitle($value)->endUse()
                ->findOne()?->getId(),
            function () use ($attribute, $value, $locale): int {
                $event = (new AttributeAvCreateEvent())->setLocale($locale)->setTitle($value)->setAttributeId($this->materialize($attribute)->id);
                $this->dispatcher->dispatch($event, TheliaEvents::ATTRIBUTE_AV_CREATE);

                return $event->getAttributeAv()->getId();
            },
            $deferred,
            $attribute,
        );
    }

    public function linkFeatureToTemplate(int $templateId, int $featureId): void
    {
        if (FeatureTemplateQuery::create()->filterByTemplateId($templateId)->filterByFeatureId($featureId)->count() > 0) {
            return;
        }

        $this->dispatcher->dispatch(new TemplateAddFeatureEvent(TemplateQuery::create()->findPk($templateId), $featureId), TheliaEvents::TEMPLATE_ADD_FEATURE);
    }

    public function linkAttributeToTemplate(int $templateId, int $attributeId): void
    {
        if (AttributeTemplateQuery::create()->filterByTemplateId($templateId)->filterByAttributeId($attributeId)->count() > 0) {
            return;
        }

        $this->dispatcher->dispatch(new TemplateAddAttributeEvent(TemplateQuery::create()->findPk($templateId), $attributeId), TheliaEvents::TEMPLATE_ADD_ATTRIBUTE);
    }

    /**
     * Creates what a deferred reference stands for, once the importer knows the row may use it.
     * A simulation creates nothing but reports the creation, and a reference that exists is returned as it is.
     */
    public function materialize(Resolved $resolved): Resolved
    {
        if (null === $resolved->deferred) {
            return $resolved;
        }

        $key = $resolved->deferred;

        $current = $this->pending[$key] ?? $this->known[$key] ?? null;

        if (null !== $current && null === $current->deferred) {
            return $current;
        }

        $creator = $this->creators[$key];
        null === $creator['parent'] || $this->materialize($creator['parent']);
        $this->creations[] = new PlannedCreation($creator['kind'], $creator['name']);

        return $this->pending[$key] = $this->dryRun ? new Resolved(null, true) : new Resolved(($creator['create'])(), false);
    }

    public function commit(): array
    {
        $creations = $this->creations;
        $this->known = array_merge($this->known, $this->pending);
        $this->pending = [];
        $this->creations = [];

        return $creations;
    }

    public function rollback(): void
    {
        $this->pending = [];
        $this->creations = [];
    }

    private function keyIn(string $locale, string $key): string
    {
        return $locale === $this->locale ? $key : $locale.'|'.$key;
    }

    private function resolve(string $kind, string $key, string $name, bool $parentPlanned, \Closure $find, \Closure $create, bool $deferred = false, ?Resolved $parent = null): Resolved
    {
        $cacheKey = $kind.'|'.mb_strtolower($key);

        if (isset($this->pending[$cacheKey]) || isset($this->known[$cacheKey])) {
            return $this->pending[$cacheKey] ?? $this->known[$cacheKey];
        }

        $id = $parentPlanned ? null : $find();

        if (null !== $id) {
            return $this->pending[$cacheKey] = new Resolved($id, false);
        }

        if (!$this->createMissing) {
            throw new Refusal(new ReportMessage('The %kind "%name" does not exist', ['%kind' => $kind, '%name' => $name]));
        }

        if ($deferred) {
            $this->creators[$cacheKey] = ['kind' => $kind, 'name' => $name, 'create' => $create, 'parent' => $parent];

            return $this->pending[$cacheKey] = new Resolved(null, true, $cacheKey);
        }

        $this->creations[] = new PlannedCreation($kind, $name);

        return $this->pending[$cacheKey] = $this->dryRun ? new Resolved(null, true) : new Resolved($create(), false);
    }
}
