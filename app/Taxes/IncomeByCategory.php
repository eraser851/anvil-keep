<?php

namespace App\Taxes;

use App\Categories\CategoryKind;
use App\Models\Category;
use App\Money\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Money in by category for a tax year (Keep 0.6, plan section F, "for
 * reference: your wage and tax statements are the record"; mockup year), by
 * the same arithmetic as Spending (App\Balances\Lines): calendar dates in the
 * year; transfers between your accounts and the cash of investment trades
 * left out; a split transaction counted line by line, each in its own
 * category; every money-in category with its signed amounts (something taken
 * back lowers it); money in with no category, a whole transaction or a line,
 * on its own row. Shown as Spending shows money in: positive.
 *
 * Here the rows themselves are read, not only their sums, so each category's
 * total links to the list of rows that add up to it.
 */
final class IncomeByCategory
{
    /**
     * @return array{groups: list<array{category: Category|null, label: string, rows: Collection<int, object>, total: Money}>, total: Money, count: int}
     */
    public function year(int $year): array
    {
        $from = sprintf('%04d-01-01', $year);
        $to = sprintf('%04d-12-31', $year);
        $in = Category::query()->with('group')->where('kind', CategoryKind::In->value)->get()->keyBy('id');
        $columns = ['t.id as transaction_id', 't.date', 't.payee', 't.account_id'];

        $whole = DB::table('transactions as t')
            ->whereBetween('t.date', [$from, $to])->whereNull('t.transfer_peer_id')->whereNull('t.investment_activity_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('transaction_splits')->whereColumn('transaction_splits.transaction_id', 't.id'))
            ->where(fn ($q) => $q->whereIn('t.category_id', $in->keys())->orWhere(fn ($q) => $q->whereNull('t.category_id')->where('t.amount_minor', '>', 0)))
            ->get([...$columns, 't.category_id', 't.amount_minor', DB::raw('null as line_id'), DB::raw('null as line'), DB::raw('null as line_memo')]);

        $lines = DB::table('transaction_splits as s')->join('transactions as t', 't.id', '=', 's.transaction_id')
            ->whereBetween('t.date', [$from, $to])->whereNull('t.transfer_peer_id')->whereNull('t.investment_activity_id')
            ->where(fn ($q) => $q->whereIn('s.category_id', $in->keys())->orWhere(fn ($q) => $q->whereNull('s.category_id')->where('s.amount_minor', '>', 0)))
            ->get([...$columns, 's.category_id', 's.amount_minor', 's.id as line_id', 's.position as line', 's.memo as line_memo']);

        $rows = $whole->concat($lines)->map(fn (object $r): object => (object) [
            'transaction_id' => (int) $r->transaction_id,
            'date' => substr((string) $r->date, 0, 10),
            'payee' => (string) $r->payee,
            'account_id' => (int) $r->account_id,
            'category_id' => $r->category_id === null ? null : (int) $r->category_id,
            'amount_minor' => (int) $r->amount_minor,
            'line_id' => $r->line_id === null ? null : (int) $r->line_id,
            'line' => $r->line === null ? null : (int) $r->line,
            'line_memo' => $r->line_memo,
        ])->sortBy(fn (object $r): string => $r->date.'|'.str_pad((string) $r->account_id, 12, '0', STR_PAD_LEFT).'|'.str_pad((string) $r->transaction_id, 12, '0', STR_PAD_LEFT).'|'.str_pad((string) ($r->line ?? 0), 4, '0', STR_PAD_LEFT))->values();

        $groups = [];

        foreach ($rows->groupBy(fn (object $r): string => (string) ($r->category_id ?? 0)) as $key => $mine) {
            $category = (int) $key === 0 ? null : $in[(int) $key];
            $groups[] = [
                'category' => $category,
                'label' => $category?->label() ?? 'No category',
                'rows' => $mine->values(),
                'total' => Money::ofMinor(array_sum($mine->pluck('amount_minor')->all())),
            ];
        }

        // By name ("Income › Dividends" before "Income › Interest"), "No category" last.
        usort($groups, static fn (array $a, array $b): int => [$a['category'] === null ? 1 : 0, $a['label']] <=> [$b['category'] === null ? 1 : 0, $b['label']]);

        return [
            'groups' => $groups,
            'total' => Money::sum(array_column($groups, 'total')),
            'count' => $rows->count(),
        ];
    }
}
