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

use CsvImporter\Parsing\NumberParser;

final readonly class RuleSetFactory
{
    private const MAX_PATTERN_LENGTH = 200;

    private const MAX_DECIMALS = 6;

    private const COMMON_KEYS = ['type', 'column', 'target'];

    private const KEYS_BY_TYPE = [
        'coefficient' => ['factor', 'ending', 'decimals'],
        'unit' => ['from', 'to'],
        'map' => ['values'],
        'fixed' => ['value'],
        'regex' => ['pattern', 'replacement'],
        'case' => ['keep'],
        'filter' => ['in', 'notIn', 'reason'],
    ];

    public function __construct(private NumberParser $numberParser)
    {
    }

    /**
     * @param list<array<string, mixed>> $rules
     *
     * @throws RuleDefinitionException
     */
    public function fromArray(array $rules): RuleSet
    {
        $built = [];

        foreach (array_values($rules) as $index => $definition) {
            $built[] = $this->build($index, $definition);
        }

        return new RuleSet($built);
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function build(int $index, mixed $definition): Rule
    {
        if (!\is_array($definition)) {
            throw new RuleDefinitionException($index, 'a rule is an object');
        }

        $type = $definition['type'] ?? null;

        if (!\is_string($type) || !isset(self::KEYS_BY_TYPE[$type])) {
            throw new RuleDefinitionException($index, \sprintf('the type %s is unknown, expected one of: %s', json_encode($type), implode(', ', array_keys(self::KEYS_BY_TYPE))));
        }

        $unknown = array_diff(array_keys($definition), self::COMMON_KEYS, self::KEYS_BY_TYPE[$type]);

        if ([] !== $unknown) {
            throw new RuleDefinitionException($index, \sprintf('the %s rule does not take: %s', $type, implode(', ', array_map('strval', $unknown))));
        }

        $column = $this->text($index, $definition, 'column', true);
        $target = $this->text($index, $definition, 'target', false);

        return match ($type) {
            'coefficient' => $this->coefficient($index, $definition, $column, $target),
            'unit' => $this->unit($index, $definition, $column, $target),
            'map' => new MapRule($column, $target, $this->map($index, $definition)),
            'fixed' => new FixedRule($column, $target, $this->text($index, $definition, 'value', true, true)),
            'regex' => $this->regex($index, $definition, $column, $target),
            'case' => new CaseRule($column, $target, $this->list($index, $definition, 'keep', false)),
            'filter' => $this->filter($index, $definition, $column, $target),
        };
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function coefficient(int $index, array $definition, string $column, ?string $target): CoefficientRule
    {
        $factor = $this->decimal($index, $definition, 'factor');

        if ($factor->isZero()) {
            throw new RuleDefinitionException($index, 'the factor must be above zero');
        }

        $ending = null;

        if (isset($definition['ending'])) {
            $endingNumber = $this->decimal($index, $definition, 'ending');

            if ('0' !== $endingNumber->integerPart()) {
                throw new RuleDefinitionException($index, 'the ending must be a fraction below one, like 0.90');
            }

            $ending = $endingNumber->fractionPart();
        }

        $decimals = 2;

        if (isset($definition['decimals'])) {
            $decimals = $definition['decimals'];

            if (!\is_int($decimals) && !(\is_string($decimals) && ctype_digit($decimals))) {
                throw new RuleDefinitionException($index, 'the decimals must be a whole number');
            }

            $decimals = (int) $decimals;

            if ($decimals > self::MAX_DECIMALS) {
                throw new RuleDefinitionException($index, \sprintf('the decimals cannot exceed %d', self::MAX_DECIMALS));
            }
        }

        return new CoefficientRule($column, $target, $this->numberParser, $factor, $ending, $decimals);
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function unit(int $index, array $definition, string $column, ?string $target): UnitRule
    {
        $from = $this->text($index, $definition, 'from', true);
        $to = $this->text($index, $definition, 'to', true);

        if (null === UnitRule::familyOf($from, $to)) {
            throw new RuleDefinitionException($index, \sprintf('the units %s and %s do not convert into each other, expected two of g, kg, mg or mm, cm, m or ml, cl, l', $from, $to));
        }

        return new UnitRule($column, $target, $this->numberParser, $from, $to);
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function regex(int $index, array $definition, string $column, ?string $target): RegexRule
    {
        $pattern = $this->text($index, $definition, 'pattern', true);
        $replacement = $this->text($index, $definition, 'replacement', true, true);

        $this->assertPattern($index, $pattern);

        return new RegexRule($column, $target, $pattern, $replacement);
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function filter(int $index, array $definition, string $column, ?string $target): FilterRule
    {
        if (null !== $target) {
            throw new RuleDefinitionException($index, 'a filter does not write a column, it takes no target');
        }

        if (isset($definition['in']) === isset($definition['notIn'])) {
            throw new RuleDefinitionException($index, 'a filter takes either in or notIn');
        }

        $keepListed = isset($definition['in']);

        return new FilterRule($column, $this->list($index, $definition, $keepListed ? 'in' : 'notIn', true), $keepListed, $this->text($index, $definition, 'reason', true));
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return array<string, string>
     */
    private function map(int $index, array $definition): array
    {
        $values = $definition['values'] ?? null;

        if (!\is_array($values) || [] === $values) {
            throw new RuleDefinitionException($index, 'values must be a table of the values to replace');
        }

        foreach ($values as $replacement) {
            if (!\is_string($replacement) && !\is_int($replacement) && !\is_float($replacement)) {
                throw new RuleDefinitionException($index, 'every replacement in values must be a text');
            }
        }

        return array_map('strval', $values);
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return ($required is true ? string : ?string)
     */
    private function text(int $index, array $definition, string $key, bool $required, bool $mayBeEmpty = false): ?string
    {
        $value = $definition[$key] ?? null;

        if (null === $value) {
            if ($required) {
                throw new RuleDefinitionException($index, \sprintf('%s is missing', $key));
            }

            return null;
        }

        if (!\is_string($value) && !\is_int($value) && !\is_float($value)) {
            throw new RuleDefinitionException($index, \sprintf('%s must be a text', $key));
        }

        $value = (string) $value;

        if ('' === trim($value) && !$mayBeEmpty) {
            throw new RuleDefinitionException($index, \sprintf('%s is empty', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return list<string>
     */
    private function list(int $index, array $definition, string $key, bool $required): array
    {
        $value = $definition[$key] ?? ($required ? null : []);

        if (!\is_array($value) || !array_is_list($value) || ($required && [] === $value)) {
            throw new RuleDefinitionException($index, \sprintf('%s must be a list of texts', $key));
        }

        foreach ($value as $item) {
            if (!\is_string($item) && !\is_int($item) && !\is_float($item)) {
                throw new RuleDefinitionException($index, \sprintf('%s must be a list of texts', $key));
            }
        }

        return array_map('strval', $value);
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function decimal(int $index, array $definition, string $key): Decimal
    {
        $text = $this->text($index, $definition, $key, true);

        try {
            return Decimal::parse($text);
        } catch (\InvalidArgumentException) {
            throw new RuleDefinitionException($index, \sprintf('%s must be a positive decimal number, like 1.8, not %s', $key, json_encode($text)));
        }
    }

    private function assertPattern(int $index, string $pattern): void
    {
        if (\strlen($pattern) > self::MAX_PATTERN_LENGTH) {
            throw new RuleDefinitionException($index, \sprintf('the pattern is longer than %d characters', self::MAX_PATTERN_LENGTH));
        }

        $delimiter = $pattern[0] ?? '';

        if ('' === $delimiter || ctype_alnum($delimiter) || '\\' === $delimiter || ctype_space($delimiter)) {
            throw new RuleDefinitionException($index, 'the pattern needs a delimiter around it, like /pattern/');
        }

        $closing = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$delimiter] ?? $delimiter;
        $end = strrpos($pattern, $closing, 1);

        if (false === $end) {
            throw new RuleDefinitionException($index, \sprintf('the pattern has no closing delimiter %s', $closing));
        }

        if (str_contains(substr($pattern, $end + 1), 'e')) {
            throw new RuleDefinitionException($index, 'the pattern modifier e is not allowed');
        }

        $warning = null;
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = preg_replace('/^preg_match\(\): /', '', $message);

            return true;
        });

        try {
            $compiled = preg_match($pattern, '');
            $error = preg_last_error_msg();
        } finally {
            restore_error_handler();
        }

        if (false === $compiled) {
            throw new RuleDefinitionException($index, \sprintf('the pattern does not compile: %s', $warning ?? $error));
        }
    }
}
