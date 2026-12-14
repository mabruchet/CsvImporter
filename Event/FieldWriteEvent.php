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

namespace CsvImporter\Event;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched before the importer changes one field of an existing product or
 * combination. A listener may refuse the write, with a warning on the line, or keep the
 * stored value quietly: the report then counts the kept fields by reason instead.
 */
#[Exclude]
final class FieldWriteEvent extends Event
{
    private ?string $refusalReason = null;
    private bool $quiet = false;

    public function __construct(
        public readonly int $jobId,
        public readonly int $lineNumber,
        public readonly bool $dryRun,
        public readonly int $productId,
        public readonly ?int $productSaleElementsId,
        public readonly string $field,
        public readonly ?string $name,
        public readonly ?string $locale,
        public readonly ?string $storedValue,
        public readonly ?string $newValue,
    ) {
    }

    public function refuse(string $reason): void
    {
        $this->refusalReason = '' === trim($reason) ? 'refused' : $reason;
        $this->quiet = false;
    }

    /**
     * Keeps the stored value without a warning on the line: the report holds one summary line per reason.
     * A refusal that asks for a warning is not turned quiet by a later call.
     */
    public function keep(string $reason): void
    {
        if ($this->isRefused() && !$this->quiet) {
            return;
        }

        $this->refusalReason = '' === trim($reason) ? 'kept' : $reason;
        $this->quiet = true;
    }

    public function isQuiet(): bool
    {
        return $this->quiet && $this->isRefused();
    }

    public function isRefused(): bool
    {
        return null !== $this->refusalReason;
    }

    public function refusalReason(): ?string
    {
        return $this->refusalReason;
    }
}
