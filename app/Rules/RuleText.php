<?php

namespace App\Rules;

use App\Models\Rule;
use App\Money\Money;
use Illuminate\Support\HtmlString;

/**
 * A rule in a sentence, as Spending › Rules shows it (mockup question VM13):
 * "When the payee is “Costco Whse”: set the payee to Costco and the category
 * to Food › Groceries." Every value is escaped.
 */
final class RuleText
{
    public static function condition(Rule $rule): HtmlString
    {
        $field = $rule->match_field === Rule::BANK ? 'the bank\'s text' : 'the payee';
        $op = match ($rule->match_op) {
            Rule::IS => 'is',
            Rule::STARTS_WITH => 'starts with',
            default => 'contains',
        };
        $parts = [sprintf('%s %s <q>%s</q>', $field, $op, e($rule->match_text))];

        if ($rule->account !== null) {
            $parts[] = 'in '.e($rule->account->name);
        }

        $direction = match ($rule->direction) {
            'out' => 'money out',
            'in' => 'money in',
            default => null,
        };

        $min = $rule->amount_min_minor === null ? null : Money::ofMinor($rule->amount_min_minor)->formatUnsigned();
        $max = $rule->amount_max_minor === null ? null : Money::ofMinor($rule->amount_max_minor)->formatUnsigned();
        $amount = match (true) {
            $min !== null && $max !== null => $min === $max ? $min : "from {$min} to {$max}",
            $max !== null => "up to {$max}",
            $min !== null => "{$min} or more",
            default => null,
        };

        if ($direction !== null || $amount !== null) {
            $parts[] = trim(($direction ?? 'an amount').' '.($amount ?? ''));
        }

        return new HtmlString('When '.implode(', ', $parts).':');
    }

    public static function actions(Rule $rule): HtmlString
    {
        $acts = [];

        if ($rule->setsPayee()) {
            $acts[] = 'set the payee to <strong>'.e((string) $rule->set_payee).'</strong>';
        }

        if ($rule->setsTransfer()) {
            $acts[] = 'mark it as a transfer to <strong>'.e((string) $rule->transferAccount?->name).'</strong>';
        } elseif ($rule->setsCategory()) {
            $acts[] = ($acts === [] ? 'set the category to ' : 'the category to ').'<strong>'.e((string) $rule->category?->label()).'</strong>';
        }

        // Keep 0.6 (Z4): the fourth action.
        if ($rule->setsTag()) {
            $acts[] = 'add the tag <strong>'.e((string) $rule->tag?->name).'</strong>';
        }

        return new HtmlString(implode(' and ', $acts).'.');
    }

    public static function sentence(Rule $rule): HtmlString
    {
        return new HtmlString(self::condition($rule).' '.self::actions($rule));
    }
}
