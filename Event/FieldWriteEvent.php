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
 * combination. A listener may refuse the write; the stored value is then kept.
 */
#[Exclude]
final class FieldWriteEvent extends Event
{
    private ?string $refusalReason = null;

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
