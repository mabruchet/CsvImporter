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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ImportMapping
{
    public const VERSION = 2;

    private const MAX_DEPTH = 32;

    /**
     * @param array<string, ColumnTarget> $targets the columns, by header
     * @param list<array<string, mixed>>  $rules   the rules as they are written in the profile
     */
    public function __construct(
        public array $targets,
        public ?string $sheet = null,
        public array $rules = [],
        public ?Grouping $grouping = null,
        public ?DefaultCombination $defaultCombination = null,
    ) {
    }

    public static function fromProposal(array $proposal): self
    {
        return new self(array_filter($proposal, static fn (?ColumnTarget $target): bool => null !== $target));
    }

    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, true, self::MAX_DEPTH, \JSON_THROW_ON_ERROR);

        if (!\is_array($decoded)) {
            throw new \InvalidArgumentException('A mapping is a list of columns');
        }

        // A column may be named "version": only a scalar there is the version of the envelope.
        if (!\array_key_exists('version', $decoded) || \is_array($decoded['version'])) {
            return new self(self::targetsFrom($decoded));
        }

        if (self::VERSION !== $decoded['version']) {
            throw new \InvalidArgumentException('The profile version "'.(\is_scalar($decoded['version']) ? (string) $decoded['version'] : \gettype($decoded['version'])).'" is not supported, this module reads up to version '.self::VERSION);
        }

        if (!\is_array($decoded['columns'] ?? null)) {
            throw new \InvalidArgumentException('A profile holds its columns in "columns"');
        }

        $sheet = $decoded['sheet'] ?? null;

        if (null !== $sheet && (!\is_string($sheet) || '' === $sheet)) {
            throw new \InvalidArgumentException('The sheet of a profile is a name');
        }

        $rules = $decoded['rules'] ?? [];

        if (!\is_array($rules) || !array_is_list($rules) || \in_array(false, array_map(\is_array(...), $rules), true)) {
            throw new \InvalidArgumentException('The rules of a profile are a list');
        }

        return new self(
            self::targetsFrom($decoded['columns']),
            $sheet,
            $rules,
            self::groupingFrom($decoded['grouping'] ?? null),
            self::defaultCombinationFrom($decoded['defaultCombination'] ?? null),
        );
    }

    public function toJson(): string
    {
        $columns = [];

        foreach ($this->targets as $header => $target) {
            $definition = ['field' => $target->field->value];

            if (null !== $target->name) {
                $definition['name'] = $target->name;
            }

            if (null !== $target->locale) {
                $definition['locale'] = $target->locale;
            }

            $columns[$header] = $definition;
        }

        $grouping = null;

        if (null !== $this->grouping) {
            $grouping = null !== $this->grouping->parentColumn
                ? ['parentColumn' => $this->grouping->parentColumn]
                : ['keyColumns' => $this->grouping->keyColumns, 'prefix' => $this->grouping->prefix];
        }

        return json_encode([
            'version' => self::VERSION,
            'sheet' => $this->sheet,
            'columns' => new \ArrayObject($columns),
            'rules' => $this->rules,
            'grouping' => $grouping,
            'defaultCombination' => null === $this->defaultCombination ? null : ['attribute' => $this->defaultCombination->attribute, 'preferred' => $this->defaultCombination->preferred],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    public function targetOf(string $header): ?ColumnTarget
    {
        return $this->targets[$header] ?? null;
    }

    public function headers(): array
    {
        return array_map('strval', array_keys($this->targets));
    }

    /**
     * The column of a field in a language; a null locale looks for the column that has none.
     */
    public function headerFor(CatalogField $field, ?string $locale = null): ?string
    {
        foreach ($this->targets as $header => $target) {
            if ($target->field === $field && $target->locale === $locale) {
                return (string) $header;
            }
        }

        return null;
    }

    /**
     * @return list<string|null> the languages the field is mapped in, null standing for the default one
     */
    public function localesOf(CatalogField $field): array
    {
        $locales = [];

        foreach ($this->targets as $target) {
            if ($target->field === $field && !\in_array($target->locale, $locales, true)) {
                $locales[] = $target->locale;
            }
        }

        return $locales;
    }

    public function featureHeaders(): array
    {
        $headers = [];

        foreach ($this->targets as $header => $target) {
            if (CatalogField::Feature === $target->field) {
                $headers[(string) $header] = (string) $target->name;
            }
        }

        return $headers;
    }

    /**
     * @param array<int|string, mixed> $columns
     *
     * @return array<string, ColumnTarget>
     */
    private static function targetsFrom(array $columns): array
    {
        $targets = [];

        foreach ($columns as $header => $definition) {
            $field = \is_array($definition) ? CatalogField::tryFrom((string) ($definition['field'] ?? '')) : null;

            if (null === $field) {
                throw new \InvalidArgumentException('The column "'.$header.'" maps an unknown field');
            }

            $locale = $definition['locale'] ?? null;

            if (null !== $locale && !\is_string($locale)) {
                throw new \InvalidArgumentException('The language of the column "'.$header.'" is a text');
            }

            $targets[(string) $header] = new ColumnTarget($field, isset($definition['name']) ? (string) $definition['name'] : null, $locale);
        }

        return $targets;
    }

    private static function groupingFrom(mixed $definition): ?Grouping
    {
        if (null === $definition) {
            return null;
        }

        $parent = \is_array($definition) ? ($definition['parentColumn'] ?? null) : null;
        $keys = \is_array($definition) ? ($definition['keyColumns'] ?? null) : null;

        if (\is_string($parent) && '' !== $parent && null === $keys) {
            return new Grouping($parent);
        }

        if (null === $parent && self::isListOfTexts($keys) && [] !== $keys && \is_string($definition['prefix'] ?? '')) {
            return new Grouping(null, $keys, $definition['prefix'] ?? '');
        }

        throw new \InvalidArgumentException('The grouping of a profile is either a parent column or key columns with a prefix');
    }

    private static function defaultCombinationFrom(mixed $definition): ?DefaultCombination
    {
        if (null === $definition) {
            return null;
        }

        $attribute = \is_array($definition) ? ($definition['attribute'] ?? null) : null;

        if (!\is_string($attribute) || '' === $attribute || !self::isListOfTexts($definition['preferred'] ?? null)) {
            throw new \InvalidArgumentException('The default combination of a profile names an attribute and a list of preferred values');
        }

        return new DefaultCombination($attribute, $definition['preferred']);
    }

    private static function isListOfTexts(mixed $value): bool
    {
        return \is_array($value) && array_is_list($value) && [] === array_filter($value, static fn (mixed $item): bool => !\is_string($item));
    }
}
