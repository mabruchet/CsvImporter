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

use CsvImporter\Event\FieldWriteEvent;
use CsvImporter\Event\RowWrittenEvent;
use CsvImporter\Report\ReportMessage;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * What happens to the fields of one row: it asks the listeners before a field of an existing
 * product or combination is written, keeps the answers they refused as warnings (or counts those they kept quietly), and remembers
 * which fields were written to tell the listeners once the row is committed.
 */
#[Exclude]
final class WriteJournal
{
    /** @var list<ReportMessage> */
    private array $warnings = [];

    /** @var array<string, int> */
    private array $kept = [];

    /** @var array<string, array{field: string, name: ?string, locale: ?string, featureId: ?int}> */
    private array $written = [];

    private ?int $productId = null;
    private ?int $saleElementId = null;
    private bool $productCreated = false;
    private bool $guardsProduct = false;
    private bool $guardsSaleElement = false;

    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly StoredValues $stored,
        private readonly ImportOptions $options,
        private readonly int $lineNumber,
    ) {
    }

    /**
     * @param bool $existing whether the product was there before this row: only then can a listener refuse one of its fields
     */
    public function bindProduct(int $productId, bool $existing, bool $created): void
    {
        $this->productId = $productId;
        $this->guardsProduct = $existing;
        $this->productCreated = $created;
    }

    public function bindSaleElement(int $saleElementId, bool $existing): void
    {
        $this->saleElementId = $saleElementId;
        $this->guardsSaleElement = $existing;
    }

    /**
     * The default sale element of the product, when the row does not name another one: it is as old as the product.
     */
    public function bindDefaultSaleElement(int $saleElementId): void
    {
        $this->bindSaleElement($saleElementId, $this->guardsProduct);
    }

    public function hasSaleElement(): bool
    {
        return null !== $this->saleElementId;
    }

    /**
     * Whether the field may be written. A listener that refuses it leaves a warning in the report.
     *
     * @param bool $newValueUnknown the value is a reference that does not exist yet, so it has no identifier to compare
     */
    public function allows(string $field, ?string $name, ?string $locale, ?string $storedValue, ?string $newValue, bool $ofTheSaleElement = false, bool $newValueUnknown = false): bool
    {
        if (($storedValue === $newValue && !$newValueUnknown) || null === $this->productId || !($ofTheSaleElement ? $this->guardsSaleElement : $this->guardsProduct)) {
            return true;
        }

        $event = new FieldWriteEvent(
            $this->options->jobId,
            $this->lineNumber,
            $this->options->dryRun,
            $this->productId,
            $ofTheSaleElement ? $this->saleElementId : null,
            $field,
            $name,
            $locale,
            $storedValue,
            $newValue,
        );
        $this->dispatcher->dispatch($event);

        if (!$event->isRefused()) {
            return true;
        }

        if ($event->isQuiet()) {
            $reason = (string) $event->refusalReason();
            $this->kept[$reason] = ($this->kept[$reason] ?? 0) + 1;

            return false;
        }

        $label = $field.(null === $name ? '' : ' '.$name).(null === $locale ? '' : ' ('.$locale.')');
        $this->warnings[] = new ReportMessage('The field %field was kept: %reason', ['%field' => $label, '%reason' => (string) $event->refusalReason()]);

        return false;
    }

    /**
     * How many fields the listeners kept without a warning, by reason.
     *
     * @return array<string, int>
     */
    public function kept(): array
    {
        return $this->kept;
    }

    public function wrote(string $field, ?string $name = null, ?string $locale = null, ?int $featureId = null): void
    {
        $this->written[$field.'|'.$name.'|'.$locale] = ['field' => $field, 'name' => $name, 'locale' => $locale, 'featureId' => $featureId];
    }

    /**
     * @return list<ReportMessage>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Tells the listeners the row is written, with the value each written field holds now.
     *
     * @param array<string, string> $cells
     */
    public function announce(array $cells): void
    {
        if ($this->options->dryRun || null === $this->productId || null === $this->saleElementId) {
            return;
        }

        $fields = [];

        foreach ($this->written as $written) {
            $fields[] = [
                'field' => $written['field'],
                'name' => $written['name'],
                'locale' => $written['locale'],
                'value' => $this->valueOf($written),
            ];
        }

        $this->dispatcher->dispatch(new RowWrittenEvent(
            $this->options->jobId,
            $this->options->profileId,
            $this->lineNumber,
            $this->productId,
            $this->saleElementId,
            $this->productCreated,
            $cells,
            $fields,
        ));
    }

    /**
     * @param array{field: string, name: ?string, locale: ?string, featureId: ?int} $written
     */
    private function valueOf(array $written): ?string
    {
        return match ($written['field']) {
            'category', 'brand', 'template' => $this->stored->product((int) $this->productId, $written['field']),
            'price', 'promo_price', 'stock', 'weight', 'ean' => $this->stored->saleElement((int) $this->saleElementId, $written['field'], $this->options->currencyId),
            'feature' => $this->stored->feature((int) $this->productId, (int) $written['featureId'], (string) $written['locale']),
            default => $this->stored->text((int) $this->productId, $written['field'], (string) $written['locale']),
        };
    }
}
