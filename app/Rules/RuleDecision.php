<?php

namespace App\Rules;

use App\Models\Rule;

/**
 * What the rules set for one transaction: for each action (the payee, the
 * category, a transfer), the first rule in order that sets it.
 */
final class RuleDecision
{
    public function __construct(
        public readonly ?Rule $payee = null,
        public readonly ?Rule $category = null,
        public readonly ?Rule $transfer = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->payee === null && $this->category === null && $this->transfer === null;
    }

    /** @return list<Rule> each rule once, in order */
    public function rules(): array
    {
        $rules = [];

        foreach ([$this->payee, $this->transfer, $this->category] as $rule) {
            if ($rule !== null && ! isset($rules[$rule->id])) {
                $rules[$rule->id] = $rule;
            }
        }

        $list = array_values($rules);
        usort($list, static fn (Rule $a, Rule $b): int => $a->position <=> $b->position);

        return $list;
    }
}
