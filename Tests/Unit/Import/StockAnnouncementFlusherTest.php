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

namespace CsvImporter\Tests\Unit\Import;

use CsvImporter\Import\StockAnnouncementFlusher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class StockAnnouncementFlusherTest extends TestCase
{
    public function testItFlushesTheAnnouncerWhenTheCoreProvidesOne(): void
    {
        $announcer = new class {
            public int $flushes = 0;

            public function flush(): void
            {
                ++$this->flushes;
            }
        };

        $flusher = new StockAnnouncementFlusher(new ServiceLocator([StockAnnouncementFlusher::ANNOUNCER => static fn (): object => $announcer]));
        $flusher->flush();
        $flusher->flush();

        self::assertSame(2, $announcer->flushes);
    }

    public function testItDoesNothingWhenTheCoreHasNoAnnouncer(): void
    {
        $flusher = new StockAnnouncementFlusher(new ServiceLocator([]));
        $flusher->flush();

        $this->addToAssertionCount(1);
    }

    public function testItDoesNothingWhenTheAnnouncerCannotBeFlushed(): void
    {
        $flusher = new StockAnnouncementFlusher(new ServiceLocator([StockAnnouncementFlusher::ANNOUNCER => static fn (): object => new \stdClass()]));
        $flusher->flush();

        $this->addToAssertionCount(1);
    }
}
