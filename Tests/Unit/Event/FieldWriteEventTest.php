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

namespace CsvImporter\Tests\Unit\Event;

use CsvImporter\Event\FieldWriteEvent;
use PHPUnit\Framework\TestCase;

final class FieldWriteEventTest extends TestCase
{
    private function event(): FieldWriteEvent
    {
        return new FieldWriteEvent(1, 2, false, 3, null, 'title', null, 'en_US', 'old', 'new');
    }

    public function testAnUntouchedEventIsNeitherRefusedNorQuiet(): void
    {
        $event = $this->event();

        self::assertFalse($event->isRefused());
        self::assertFalse($event->isQuiet());
        self::assertNull($event->refusalReason());
    }

    public function testKeepRefusesTheWriteQuietly(): void
    {
        $event = $this->event();
        $event->keep('written elsewhere');

        self::assertTrue($event->isRefused());
        self::assertTrue($event->isQuiet());
        self::assertSame('written elsewhere', $event->refusalReason());
    }

    public function testRefuseStaysLoud(): void
    {
        $event = $this->event();
        $event->refuse('edited by hand');

        self::assertTrue($event->isRefused());
        self::assertFalse($event->isQuiet());
    }

    public function testAQuietKeepDoesNotHideARefusalThatAsksForAWarning(): void
    {
        $event = $this->event();
        $event->refuse('edited by hand');
        $event->keep('written elsewhere');

        self::assertFalse($event->isQuiet());
        self::assertSame('edited by hand', $event->refusalReason());
    }

    public function testARefusalAfterAKeepTurnsItLoud(): void
    {
        $event = $this->event();
        $event->keep('written elsewhere');
        $event->refuse('edited by hand');

        self::assertFalse($event->isQuiet());
        self::assertSame('edited by hand', $event->refusalReason());
    }
}
