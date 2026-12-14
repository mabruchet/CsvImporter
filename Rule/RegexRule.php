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

namespace CsvImporter\Rule;

use CsvImporter\Report\ReportMessage;

final readonly class RegexRule extends ColumnRule
{
    /**
     * A pattern that backtracks without end gives up this early, so that one bad pattern cannot hold an import of
     * hundreds of thousands of lines for hours. The limit of the host stays when it is lower.
     */
    private const BACKTRACK_LIMIT = 100000;

    public function __construct(string $column, ?string $target, private string $pattern, private string $replacement)
    {
        parent::__construct($column, $target);
    }

    public function apply(array $cells, ?string $decimalSeparator): RuleOutcome
    {
        $value = $cells[$this->column()] ?? null;

        if (null === $value) {
            return RuleOutcome::applied($cells);
        }

        $hostLimit = (string) \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) min(self::BACKTRACK_LIMIT, '' === $hostLimit ? self::BACKTRACK_LIMIT : (int) $hostLimit));
        set_error_handler(static fn (): bool => true);

        try {
            $result = preg_replace($this->pattern, $this->replacement, $value);
            $error = preg_last_error_msg();
        } finally {
            restore_error_handler();

            if ('' !== $hostLimit) {
                ini_set('pcre.backtrack_limit', $hostLimit);
            }
        }

        if (null === $result) {
            return RuleOutcome::failed(new ReportMessage('The regular expression could not be applied to the column "%column": %error', ['%column' => $this->column(), '%error' => $error]));
        }

        return RuleOutcome::applied($this->written($cells, $result));
    }
}
