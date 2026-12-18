<?php

namespace App\Taxes;

use App\Models\TaxTag;
use App\Money\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What each tax tag counts in a tax year (Keep 0.6, plan sections A and Z21),
 * worked out from the rows every time, never stored:
 *
 * - an item counts in the year of its date (a split line, its transaction's
 *   date), or in the year the person moved it to (Z5);
 * - a tag counts each item's whole amount; a tag's total is what was spent,
 *   given, withheld or paid: minus the sum of its items as Keep stores them
 *   (money out is minus), so a refund (plus) lowers it (Z21);
 * - a retired tag still counts.
 */
final class TagTotals
{
    /**
     * Every tagged item counted in a year, one row per tag on an item, in the
     * list's order, then by date.
     *
     * @return Collection<int, object{link_id: int, tax_tag_id: int, set_by: string, rule_id: int|null, category_id: int|null, transaction_id: int, line: int|null, line_id: int|null, date: string, amount_minor: int, tax_year: int, moved_from: int|null, moved_reason: string|null, payee: string, account_id: int, line_memo: string|null, category: int|null}>
     */
    public function items(int $year): Collection
    {
        $from = sprintf('%04d-01-01', $year);
        $to = sprintf('%04d-12-31', $year);

        $rows = DB::table('tax_tag_links as l')
            ->leftJoin('transaction_splits as s', 's.id', '=', 'l.transaction_split_id')
            ->join('transactions as t', fn ($j) => $j->on('t.id', '=', 'l.transaction_id')->orOn('t.id', '=', 's.transaction_id'))
            ->join('tax_tags as g', 'g.id', '=', 'l.tax_tag_id')
            ->where(fn ($q) => $q->where('l.tax_year', $year)
                ->orWhere(fn ($q) => $q->whereNull('l.tax_year')->whereBetween('t.date', [$from, $to])))
            ->orderBy('g.position')->orderBy('g.id')->orderBy('t.date')->orderBy('t.account_id')->orderBy('t.id')->orderBy('s.position')
            ->get([
                'l.id as link_id', 'l.tax_tag_id', 'l.set_by', 'l.rule_id', 'l.category_id', 'l.tax_year as moved_to', 'l.moved_reason',
                't.id as transaction_id', 't.date', 't.payee', 't.account_id', 't.amount_minor as whole_minor', 't.category_id as whole_category',
                's.id as line_id', 's.position as line', 's.amount_minor as line_minor', 's.memo as line_memo', 's.category_id as line_category',
            ]);

        return $rows->map(function (object $r) use ($year): object {
            $dateYear = (int) substr((string) $r->date, 0, 4);

            return (object) [
                'link_id' => (int) $r->link_id,
                'tax_tag_id' => (int) $r->tax_tag_id,
                'set_by' => (string) $r->set_by,
                'rule_id' => $r->rule_id === null ? null : (int) $r->rule_id,
                'category_id' => $r->category_id === null ? null : (int) $r->category_id,
                'transaction_id' => (int) $r->transaction_id,
                'line' => $r->line === null ? null : (int) $r->line,
                'line_id' => $r->line_id === null ? null : (int) $r->line_id,
                'date' => substr((string) $r->date, 0, 10),
                'amount_minor' => (int) ($r->line_id === null ? $r->whole_minor : $r->line_minor),
                'tax_year' => $year,
                'moved_from' => $r->moved_to !== null && (int) $r->moved_to !== $dateYear ? $dateYear : null,
                'moved_reason' => $r->moved_to !== null ? $r->moved_reason : null,
                'payee' => (string) $r->payee,
                'account_id' => (int) $r->account_id,
                'line_memo' => $r->line_memo,
                'category' => $r->line_id === null ? ($r->whole_category === null ? null : (int) $r->whole_category) : ($r->line_category === null ? null : (int) $r->line_category),
            ];
        })->values();
    }

    /**
     * Each tag's items and total in a year, every tag in the list's order
     * (a tag with nothing that year shows 0 and $0.00).
     *
     * @return Collection<int, array{tag: TaxTag, count: int, total: Money, by: array{rule: int, category: int, you: int}}>
     */
    public function byTag(int $year): Collection
    {
        $items = $this->items($year)->groupBy('tax_tag_id');

        return TaxTag::query()->orderBy('position')->orderBy('id')->get()->map(function (TaxTag $tag) use ($items): array {
            $mine = $items->get($tag->id, collect());
            $by = ['rule' => 0, 'category' => 0, 'you' => 0];

            foreach ($mine as $item) {
                $by[$item->set_by] = ($by[$item->set_by] ?? 0) + 1;
            }

            return [
                'tag' => $tag,
                'count' => $mine->count(),
                'total' => self::total($mine->pluck('amount_minor')->all()),
                'by' => $by,
            ];
        })->values();
    }

    /**
     * Z21: what was spent, given, withheld or paid, from amounts as Keep
     * stores them: minus their sum.
     *
     * @param  list<int>  $amounts  in whole cents, money out minus
     */
    public static function total(array $amounts): Money
    {
        return Money::ofMinor(-array_sum($amounts));
    }

    /**
     * The years the Year tab offers: every year something counts in, and
     * this year.
     *
     * @return list<int> newest first
     */
    public function years(int $current): array
    {
        $years = [$current => true];
        $moved = DB::table('tax_tag_links')->whereNotNull('tax_year')->distinct()->pluck('tax_year');

        foreach ($moved as $y) {
            $years[(int) $y] = true;
        }

        $dates = DB::table('tax_tag_links as l')
            ->leftJoin('transaction_splits as s', 's.id', '=', 'l.transaction_split_id')
            ->join('transactions as t', fn ($j) => $j->on('t.id', '=', 'l.transaction_id')->orOn('t.id', '=', 's.transaction_id'))
            ->whereNull('l.tax_year')
            ->selectRaw('min(t.date) as first, max(t.date) as last')
            ->first();

        if ($dates !== null && $dates->first !== null) {
            for ($y = (int) substr((string) $dates->first, 0, 4); $y <= (int) substr((string) $dates->last, 0, 4); $y++) {
                $years[$y] = true;
            }
        }

        $list = array_keys($years);
        rsort($list);

        return $list;
    }
}
