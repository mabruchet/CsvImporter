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

use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Report\ReportMessage;
use CsvImporter\Rule\RuleDefinitionException;
use CsvImporter\Rule\RuleSetFactory;

/**
 * Checks the rules of a mapping before the profile is kept: their definition, then, when the
 * first lines of the file are at hand, their effect on those lines.
 */
final readonly class RuleValidator
{
    public const REFUSED = 'The rules of the profile cannot be applied: %reason';
    public const FAILED_ON_SAMPLE = 'The rules fail on the first lines of the file: %reason';

    public function __construct(private RuleSetFactory $ruleSets)
    {
    }

    /**
     * @param list<array<string, string>> $sample the first lines of the file, by column
     *
     * @return list<ReportMessage>
     */
    public function validate(ImportMapping $mapping, array $sample = [], ?string $decimalSeparator = null): array
    {
        if ([] === $mapping->rules) {
            return [];
        }

        try {
            $rules = $this->ruleSets->fromArray($mapping->rules);
        } catch (RuleDefinitionException $refused) {
            return [new ReportMessage(self::REFUSED, ['%reason' => $refused->getMessage()])];
        }

        return array_map(
            static fn (string $problem): ReportMessage => new ReportMessage(self::FAILED_ON_SAMPLE, ['%reason' => $problem]),
            $rules->trySample($sample, $decimalSeparator),
        );
    }

    /**
     * @return list<string> the columns the rules create, none when the rules cannot be read
     */
    public function producedColumns(ImportMapping $mapping): array
    {
        try {
            return $this->ruleSets->fromArray($mapping->rules)->producedColumns();
        } catch (RuleDefinitionException) {
            return [];
        }
    }
}
