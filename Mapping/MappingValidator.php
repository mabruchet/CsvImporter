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

namespace CsvImporter\Mapping;

use CsvImporter\Import\ImportMode;
use CsvImporter\Report\ReportMessage;

final readonly class MappingValidator
{
    /**
     * Without the languages of the shop, a column is checked for the shape of its language only.
     */
    public function __construct(private ?ShopLocales $shopLocales = null)
    {
    }

    public function validate(ImportMapping $mapping, ImportMode $mode): array
    {
        $issues = [];
        $seen = [];
        $default = $this->shopLocales?->default();
        $active = $this->shopLocales?->active();

        foreach ($mapping->targets as $header => $target) {
            $column = (string) $header;

            if (null !== $target->locale) {
                if (!$target->field->isLocalized()) {
                    $issues[] = new ReportMessage('The column "%column" cannot be given a language', ['%column' => $column]);
                } elseif (1 !== preg_match('/^[a-z]{2}_[A-Z]{2}$/', $target->locale)) {
                    $issues[] = new ReportMessage('The language of the column "%column" must look like "fr_FR"', ['%column' => $column]);
                } elseif (null !== $active && !\in_array($target->locale, $active, true)) {
                    $issues[] = new ReportMessage('The language "%locale" of the column "%column" is not a language of the shop', ['%locale' => $target->locale, '%column' => $column]);
                }
            }

            if (CatalogField::Attribute === $target->field && '' === trim((string) $target->name)) {
                $issues[] = new ReportMessage('The column "%column" needs the name of its attribute', ['%column' => $column]);
            }

            if (CatalogField::Feature === $target->field || CatalogField::Attribute === $target->field) {
                continue;
            }

            $locale = $target->locale ?? ($target->field->isLocalized() ? $default : null);
            $key = $target->field->value.'|'.$locale;

            if (isset($seen[$key])) {
                $issues[$key.'-duplicate'] = new ReportMessage('The field "%field" is mapped to several columns', ['%field' => null === $locale ? $target->field->value : $target->field->value.' ('.$locale.')']);
            }

            $seen[$key] = true;
        }

        if (null === $mapping->headerFor(CatalogField::Reference)) {
            array_unshift($issues, new ReportMessage('The column holding the reference is required'));
        }

        return array_values($issues);
    }
}
