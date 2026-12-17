<?php

namespace App\Taxes;

use App\Models\Rule;
use App\Models\TaxTagDismissal;
use App\Models\TaxTagLink;
use App\Models\Transaction;
use App\Support\DateOnly;
use App\Support\Show;

/**
 * "What it did" on a rule that adds a tag (Keep 0.6, mockup rule-tag): how
 * many items it tagged in each tax year, and the items the person took its
 * tag off, which it never tags again.
 */
final class RuleTags
{
    /**
     * @return array{years: array<int, int>, removed: list<string>}|null
     */
    public static function did(Rule $rule): ?array
    {
        if (! $rule->setsTag()) {
            return null;
        }

        $years = [];

        foreach (TaxTagLink::query()->with('transaction')->where('rule_id', $rule->id)->whereNotNull('transaction_id')->get() as $link) {
            $year = $link->tax_year ?? (int) DateOnly::parse($link->transaction->date)->format('Y');
            $years[$year] = ($years[$year] ?? 0) + 1;
        }

        krsort($years);
        $removed = [];
        $gone = TaxTagDismissal::query()->where('rule_id', $rule->id)->where('tax_tag_id', $rule->tax_tag_id)->whereNotNull('transaction_id')->pluck('transaction_id');

        foreach (Transaction::query()->with('account')->whereIn('id', $gone)->orderBy('date')->get() as $t) {
            $removed[] = sprintf('%s, %s, %s (%s%s)', $t->payee, Show::shortDay($t->date), $t->amount()->formatSigned(), $t->account->name, $t->memo !== null ? ', '.$t->memo : '');
        }

        return ['years' => $years, 'removed' => $removed];
    }
}
