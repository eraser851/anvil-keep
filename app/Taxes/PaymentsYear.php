<?php

namespace App\Taxes;

use App\Models\TaxPayment;
use App\Models\TaxTag;
use App\Models\TaxTarget;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use Illuminate\Support\Collection;

/**
 * Payments and withholding for a tax year (Keep 0.6, plan section C; Z11,
 * Z12; mockups payments, payments-empty, payments-first), worked out from
 * the rows every time:
 *
 * - payments by whom they were paid to, each with its total for the year
 *   (its own tax year, never its date's), what of it was paid in another
 *   year, the target the person typed and "paid less your target", an exact
 *   subtraction and nothing more; copied periods not yet recorded count in
 *   no total;
 * - withholding from the lines tagged with a Withholding tag (Z21: what was
 *   withheld), by tag and by month, with the paychecks they are on and their
 *   gross pay; withholding typed from a statement listed apart, in no total
 *   with the tagged lines, so nothing counts twice;
 * - the items tagged with an Estimated payment tag that no payment names yet.
 */
final class PaymentsYear
{
    public function __construct(private readonly TagTotals $totals) {}

    /**
     * @return list<array{paid_to: string, rows: Collection<int, TaxPayment>, recorded: int, waiting: int, total: Money, in_year: Money, elsewhere: list<array{when: string, total: Money}>, all_estimated: bool, target: TaxTarget|null, difference: Money|null}>
     */
    public function byPayee(int $year): array
    {
        $payments = TaxPayment::query()->with(['transaction.account', 'line'])->where('tax_year', $year)->where('from_statement', false)
            ->orderByRaw('paid_on is null')->orderBy('paid_on')->orderBy('due_on')->orderBy('id')->get();
        $targets = TaxTarget::query()->where('tax_year', $year)->get()->keyBy('paid_to');
        $names = array_values(array_unique([...$payments->pluck('paid_to')->all(), ...$targets->keys()->all()]));
        usort($names, static function (string $a, string $b): int {
            $order = array_flip(TaxPayment::PAYEES);

            return [$order[$a] ?? 99, $a] <=> [$order[$b] ?? 99, $b];
        });

        $out = [];

        foreach ($names as $paidTo) {
            $rows = $payments->where('paid_to', $paidTo)->values();
            $recorded = $rows->reject(fn (TaxPayment $p): bool => $p->isWaiting());
            $total = Money::ofMinor(array_sum($recorded->pluck('amount_minor')->all()));
            $later = $recorded->filter(fn (TaxPayment $p): bool => $p->paid_on !== null && (int) $p->paid_on->format('Y') !== $year);
            $elsewhere = [];

            foreach ($later->groupBy(fn (TaxPayment $p): string => $p->paid_on->format('Y')) as $y => $group) {
                $months = $group->map(fn (TaxPayment $p): string => $p->paid_on->format('F Y'))->unique();
                $elsewhere[] = ['when' => $months->count() === 1 ? $months->first() : (string) $y, 'total' => Money::ofMinor(array_sum($group->pluck('amount_minor')->all()))];
            }

            $target = $targets->get($paidTo);
            $out[] = [
                'paid_to' => $paidTo,
                'rows' => $rows,
                'recorded' => $recorded->count(),
                'waiting' => $rows->count() - $recorded->count(),
                'total' => $total,
                'in_year' => $total->minus(Money::ofMinor(array_sum($later->pluck('amount_minor')->all()))),
                'elsewhere' => $elsewhere,
                'all_estimated' => $recorded->isNotEmpty() && $recorded->every(fn (TaxPayment $p): bool => $p->kind === TaxPayment::ESTIMATED),
                'target' => $target,
                'difference' => $target === null ? null : $total->minus(Money::ofMinor($target->amount_minor)),
            ];
        }

        return $out;
    }

    /**
     * A linked payment whose transaction or line no longer shows the same
     * money out (it changed after the payment was recorded): what it shows
     * now. Null when it matches or isn't linked.
     */
    public static function nowShows(TaxPayment $payment): ?Money
    {
        if ($payment->transaction_id === null || $payment->amount_minor === null) {
            return null;
        }

        $item = $payment->transaction_split_id !== null ? $payment->line : $payment->transaction;

        if ($item === null) {
            return null;
        }

        $out = $item->amount()->negated();

        return $out->minor() === $payment->amount_minor ? null : $out;
    }

    /**
     * Withholding typed from a statement for the year, with its total.
     *
     * @return array{rows: Collection<int, TaxPayment>, total: Money}
     */
    public function fromStatements(int $year): array
    {
        $rows = TaxPayment::query()->where('tax_year', $year)->where('from_statement', true)->orderBy('paid_to')->orderBy('id')->get();

        return ['rows' => $rows, 'total' => Money::ofMinor(array_sum($rows->pluck('amount_minor')->all()))];
    }

    /**
     * Withholding from tagged lines (Z11, Z21).
     *
     * @return array{items: Collection<int, object>, by_tag: list<array{tag: TaxTag, count: int, total: Money}>, total: Money, by_month: list<array{month: string, total: Money, paychecks: int}>, paychecks: list<array{transaction: Transaction, gross: Money, withheld: Money}>, gross: Money, example: Transaction|null}
     */
    public function withholding(int $year): array
    {
        $tags = TaxTag::query()->where('purpose', TagPurpose::Withholding->value)->orderBy('position')->orderBy('id')->get()->keyBy('id');
        $items = $this->totals->items($year)->filter(fn (object $i): bool => $tags->has($i->tax_tag_id))->values();
        $byTag = [];

        foreach ($tags as $tag) {
            $mine = $items->where('tax_tag_id', $tag->id);

            if ($mine->isNotEmpty()) {
                $byTag[] = ['tag' => $tag, 'count' => $mine->count(), 'total' => TagTotals::total($mine->pluck('amount_minor')->all())];
            }
        }

        $byMonth = [];
        $paychecksIn = [];

        foreach ($items->sortBy('date') as $item) {
            $month = substr($item->date, 0, 7);
            $byMonth[$month] = ($byMonth[$month] ?? 0) - $item->amount_minor;
            $paychecksIn[$month][$item->transaction_id] = true;
        }

        ksort($byMonth);
        $ids = $items->pluck('transaction_id')->unique()->values();
        $transactions = Transaction::query()->with(['account', 'splits'])->whereIn('id', $ids)->orderBy('date')->orderBy('id')->get();
        $paychecks = [];

        foreach ($transactions as $t) {
            $gross = array_sum($t->splits->filter(fn (TransactionSplit $l): bool => $l->amount_minor > 0)->pluck('amount_minor')->all());
            $paychecks[] = [
                'transaction' => $t,
                'gross' => Money::ofMinor($gross),
                'withheld' => TagTotals::total($items->where('transaction_id', $t->id)->pluck('amount_minor')->all()),
            ];
        }

        return [
            'items' => $items,
            'by_tag' => $byTag,
            'total' => TagTotals::total($items->pluck('amount_minor')->all()),
            'by_month' => array_map(static fn (string $m, int $v): array => ['month' => $m, 'total' => Money::ofMinor($v), 'paychecks' => count($paychecksIn[$m])], array_keys($byMonth), array_values($byMonth)),
            'paychecks' => $paychecks,
            'gross' => Money::sum(array_column($paychecks, 'gross')),
            'example' => $transactions->filter(fn (Transaction $t): bool => $t->splits->isNotEmpty())->last(),
        ];
    }

    /**
     * Money out tagged with an Estimated payment tag in the year that no
     * payment names yet: each offers "Record as a payment".
     *
     * @return Collection<int, object>
     */
    public function notRecorded(int $year): Collection
    {
        $tags = TaxTag::query()->where('purpose', TagPurpose::EstimatedPayment->value)->pluck('id')->all();
        $linkedLines = TaxPayment::query()->whereNotNull('transaction_split_id')->pluck('transaction_split_id')->all();
        $linkedWhole = TaxPayment::query()->whereNotNull('transaction_id')->whereNull('transaction_split_id')->pluck('transaction_id')->all();

        return $this->totals->items($year)
            ->filter(fn (object $i): bool => in_array($i->tax_tag_id, $tags, true) && $i->amount_minor < 0)
            ->reject(fn (object $i): bool => $i->line_id !== null ? in_array($i->line_id, $linkedLines, true) : in_array($i->transaction_id, $linkedWhole, true))
            ->unique(fn (object $i): string => $i->transaction_id.'|'.($i->line_id ?? '-'))
            ->sortBy('date')
            ->values();
    }

    /** Whether anything is recorded for the year: a payment, a copied period, a target or a statement's figure. */
    public static function any(int $year): bool
    {
        return TaxPayment::query()->where('tax_year', $year)->exists() || TaxTarget::query()->where('tax_year', $year)->exists();
    }
}
