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

namespace CsvImporter\Reader;

interface TabularReader
{
    /**
     * @return list<string>
     */
    public function headers(): array;

    /**
     * @return iterable<SourceRow>
     */
    public function rows(): iterable;
}
