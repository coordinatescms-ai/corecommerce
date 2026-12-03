<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Rules;

class RuleEvaluator
{
    private array $context = [];

    public function setContext(array $context): void
    {
        $this->context = $context;
    }

    public function getContext(): array
    {
        return $this->context;
    }

    public function evaluate(array $rule): bool
    {
        $condition = $rule['condition'] ?? null;
        $operator = $rule['operator'] ?? '==';
        $value = $rule['value'] ?? null;

        if ($condition === null) {
            return true;
        }

        $actualValue = $this->getValue($condition);

        return $this->compare($actualValue, $operator, $value);
    }

    private function getValue(string $path): mixed
    {
        $keys = explode('.', $path);
        $value = $this->context;

        foreach ($keys as $key) {
            if (is_array($value) && isset($value[$key])) {
                $value = $value[$key];
            } else {
                return null;
            }
        }

        return $value;
    }

    private function compare(mixed $actual, string $operator, mixed $expected): bool
    {
        switch ($operator) {
            case '==':
                return $actual == $expected;
            case '===':
                return $actual === $expected;
            case '!=':
                return $actual != $expected;
            case '!==':
                return $actual !== $expected;
            case '>':
                return $actual > $expected;
            case '>=':
                return $actual >= $expected;
            case '<':
                return $actual < $expected;
            case '<=':
                return $actual <= $expected;
            case 'in':
                return is_array($expected) && in_array($actual, $expected, true);
            case 'not_in':
                return is_array($expected) && !in_array($actual, $expected, true);
            case 'contains':
                return is_string($actual) && is_string($expected) && str_contains($actual, $expected);
            case 'starts_with':
                return is_string($actual) && is_string($expected) && str_starts_with($actual, $expected);
            case 'ends_with':
                return is_string($actual) && is_string($expected) && str_ends_with($actual, $expected);
            case 'regex':
                return is_string($actual) && is_string($expected) && preg_match($expected, $actual) === 1;
            case 'is_null':
                return $actual === null;
            case 'is_not_null':
                return $actual !== null;
            case 'is_empty':
                return empty($actual);
            case 'is_not_empty':
                return !empty($actual);
            case 'between':
                return is_array($expected) && count($expected) === 2 && $actual >= $expected[0] && $actual <= $expected[1];
            default:
                return false;
        }
    }

    public function evaluateRules(array $rules): bool
    {
        if (empty($rules)) {
            return true;
        }

        foreach ($rules as $rule) {
            if (!$this->evaluate($rule)) {
                return false;
            }
        }

        return true;
    }

    public function evaluateAny(array $rules): bool
    {
        if (empty($rules)) {
            return true;
        }

        foreach ($rules as $rule) {
            if ($this->evaluate($rule)) {
                return true;
            }
        }

        return false;
    }
}
