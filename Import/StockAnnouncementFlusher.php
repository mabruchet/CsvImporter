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

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Tells the stock listeners what the lines already committed changed, instead of leaving it all for the
 * end of the command.
 *
 * Newer cores keep every stock change made while a transaction is open until the command ends, then read all
 * of them back at once: on a file of hundreds of thousands of lines that final reading is what the process
 * peaks on. The service that does it does not exist on older cores, so it is looked up by its identifier,
 * never named as a type, and its absence is not an error.
 */
final readonly class StockAnnouncementFlusher
{
    public const ANNOUNCER = 'Thelia\Domain\Catalog\Stock\StockLevelAnnouncer';

    public function __construct(
        #[AutowireLocator(['?Thelia\Domain\Catalog\Stock\StockLevelAnnouncer'])]
        private ContainerInterface $services,
    ) {
    }

    public function flush(): void
    {
        if (!$this->services->has(self::ANNOUNCER)) {
            return;
        }

        $announcer = $this->services->get(self::ANNOUNCER);

        if (\is_object($announcer) && method_exists($announcer, 'flush')) {
            $announcer->flush();
        }
    }
}
