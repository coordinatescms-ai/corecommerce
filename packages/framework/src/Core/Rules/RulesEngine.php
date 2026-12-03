<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Rules;

class RulesEngine
{
    private RuleEvaluator $evaluator;
    private array $ruleSets = [];

    public function __construct(RuleEvaluator $evaluator)
    {
        $this->evaluator = $evaluator;
    }

    public function addRuleSet(string $name, array $rules): void
    {
        $this->ruleSets[$name] = $rules;
    }

    public function getRuleSet(string $name): array
    {
        return $this->ruleSets[$name] ?? [];
    }

    public function hasRuleSet(string $name): bool
    {
        return isset($this->ruleSets[$name]);
    }

    public function removeRuleSet(string $name): void
    {
        unset($this->ruleSets[$name]);
    }

    public function evaluate(string $ruleSet, array $context = []): bool
    {
        if (!isset($this->ruleSets[$ruleSet])) {
            return true;
        }

        $this->evaluator->setContext($context);
        $rules = $this->ruleSets[$ruleSet];

        return $this->evaluator->evaluateRules($rules);
    }

    public function evaluateAny(string $ruleSet, array $context = []): bool
    {
        if (!isset($this->ruleSets[$ruleSet])) {
            return true;
        }

        $this->evaluator->setContext($context);
        $rules = $this->ruleSets[$ruleSet];

        return $this->evaluator->evaluateAny($rules);
    }

    public function evaluateWithOperator(string $ruleSet, string $operator, array $context = []): bool
    {
        if (!isset($this->ruleSets[$ruleSet])) {
            return true;
        }

        $this->evaluator->setContext($context);
        $rules = $this->ruleSets[$ruleSet];

        if ($operator === 'AND') {
            return $this->evaluator->evaluateRules($rules);
        } elseif ($operator === 'OR') {
            return $this->evaluator->evaluateAny($rules);
        }

        return false;
    }

    public function addRule(string $ruleSet, array $rule): void
    {
        if (!isset($this->ruleSets[$ruleSet])) {
            $this->ruleSets[$ruleSet] = [];
        }

        $this->ruleSets[$ruleSet][] = $rule;
    }

    public function addRuleGroup(string $ruleSet, array $rules, string $operator = 'AND'): void
    {
        if (!isset($this->ruleSets[$ruleSet])) {
            $this->ruleSets[$ruleSet] = [];
        }

        $this->ruleSets[$ruleSet][] = [
            'type' => 'group',
            'operator' => $operator,
            'rules' => $rules,
        ];
    }

    public function getRuleSets(): array
    {
        return $this->ruleSets;
    }

    public function clear(): void
    {
        $this->ruleSets = [];
    }

    public function loadFromConfig(array $config): void
    {
        foreach ($config as $name => $rules) {
            $this->addRuleSet($name, $rules);
        }
    }
}
