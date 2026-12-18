<?php

namespace App\Taxes;

use App\Models\Account;
use App\Models\TaxManualItem;
use App\Models\TaxTag;
use App\Money\Money;
use Illuminate\Support\Collection;

/**
 * Medical and charitable giving for a tax year (Keep 0.6, plan section D,
 * Z13; mockups medical and charitable), from the tags whose purpose is
 * Medical or Charitable giving, worked out from TagTotals::items() every
 * time:
 *
 * - an item counts once in a purpose, whatever number of that purpose's tags
 *   it carries (two Medical tags on one prescription don't count it twice);
 * - an item counts in its tax year as TagTotals has it (its date's, or the
 *   year it was moved to, Z5);
 * - each figure is what was spent or given (Z21): minus the items' sum as
 *   Keep stores them, so a refund lowers it;
 * - gifts not in money are the hand-typed items of the year, at the value the
 *   person stated (Keep values nothing); they are not in any tag's total.
 */
final class PurposeItems
{
    public function __construct(private readonly TagTotals $totals) {}

    /**
     * The items of a purpose in a year, one per item, by date: each as
     * TagTotals::items() has it, with `spent` (Z21) and `tags` (the names of
     * that purpose's tags on it).
     *
     * @return Collection<int, object>
     */
    public function items(int $year, TagPurpose $purpose): Collection
    {
        $tags = TaxTag::query()->where('purpose', $purpose->value)->pluck('name', 'id');
        $byItem = [];

        foreach ($this->totals->items($year) as $item) {
            if (! $tags->has($item->tax_tag_id)) {
                continue;
            }

            $key = $item->transaction_id.'|'.($item->line_id ?? '-');

            if (isset($byItem[$key])) {
                $byItem[$key]->tags[] = $tags[$item->tax_tag_id];

                continue;
            }

            $item->spent = -$item->amount_minor;
            $item->tags = [$tags[$item->tax_tag_id]];
            $byItem[$key] = $item;
        }

        return collect(array_values($byItem))
            ->sortBy(fn (object $i): string => $i->date.'|'.str_pad((string) $i->account_id, 12, '0', STR_PAD_LEFT).'|'.str_pad((string) $i->transaction_id, 12, '0', STR_PAD_LEFT).'|'.str_pad((string) ($i->line ?? 0), 4, '0', STR_PAD_LEFT))
            ->values();
    }

    /**
     * Medical for a year: the items, the total, by paying account and by payee
     * (each with its count and total, in name order), and the refunds.
     *
     * @return array{items: Collection<int, object>, total: Money, by_account: list<array{account_id: int, name: string, count: int, total: Money}>, by_payee: list<array{payee: string, count: int, total: Money}>, refunds: Collection<int, object>}
     */
    public function medical(int $year): array
    {
        $items = $this->items($year, TagPurpose::Medical);
        $names = Account::query()->pluck('name', 'id');

        $byAccount = $items->groupBy('account_id')->map(fn (Collection $rows, int|string $id): array => [
            'account_id' => (int) $id,
            'name' => (string) ($names[(int) $id] ?? ''),
            'count' => $rows->count(),
            'total' => self::sum($rows),
        ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        $byPayee = $items->groupBy('payee')->map(fn (Collection $rows, int|string $payee): array => [
            'payee' => (string) $payee,
            'count' => $rows->count(),
            'total' => self::sum($rows),
        ])->sortBy('payee', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return [
            'items' => $items,
            'total' => self::sum($items),
            'by_account' => $byAccount,
            'by_payee' => $byPayee,
            'refunds' => $items->filter(fn (object $i): bool => $i->spent < 0)->values(),
        ];
    }

    /**
     * Charitable giving for a year: money given (the tagged items), gifts not
     * in money (typed by hand), each with its total, and both together by
     * recipient (in name order).
     *
     * @return array{money: Collection<int, object>, given: Money, goods: Collection<int, TaxManualItem>, not_in_money: Money, together: Money, by_recipient: list<array{recipient: string, total: Money}>}
     */
    public function charitable(int $year): array
    {
        $money = $this->items($year, TagPurpose::Charitable);
        $goods = TaxManualItem::query()->with('tag')->where('tax_year', $year)->orderBy('date')->orderBy('id')->get();
        $given = self::sum($money);
        $notInMoney = Money::ofMinor(array_sum($goods->pluck('amount_minor')->all()));
        $byRecipient = [];

        foreach ($money as $item) {
            $byRecipient[$item->payee] = ($byRecipient[$item->payee] ?? 0) + $item->spent;
        }

        foreach ($goods as $gift) {
            $byRecipient[$gift->recipient] = ($byRecipient[$gift->recipient] ?? 0) + $gift->amount_minor;
        }

        uksort($byRecipient, static fn (int|string $a, int|string $b): int => strnatcasecmp((string) $a, (string) $b));

        return [
            'money' => $money,
            'given' => $given,
            'goods' => $goods,
            'not_in_money' => $notInMoney,
            'together' => $given->plus($notInMoney),
            'by_recipient' => array_map(static fn (int|string $r, int $total): array => ['recipient' => (string) $r, 'total' => Money::ofMinor($total)], array_keys($byRecipient), array_values($byRecipient)),
        ];
    }

    /** @param  Collection<int, object>  $items */
    public static function sum(Collection $items): Money
    {
        return Money::ofMinor(array_sum($items->pluck('spent')->all()));
    }
}
