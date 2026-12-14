<?php

namespace App\Invest;

use App\Money\Money;
use Illuminate\Support\Facades\DB;

/**
 * What each investment account's holdings are worth at the end of a day (Keep
 * 0.5, plan section F and step 12): for net worth, Home and Spending ›
 * Accounts, where an investment account counts as its cash plus this.
 *
 * The same figure as Holdings' value column ({@see Holdings::on()}): the
 * replay's open lots on the day ({@see Lots::openOn()}), each holding valued
 * by {@see HoldingValue::of()} at the latest stored price on or before the day
 * (rounded once per holding; one never priced at its open basis, a basis
 * missing as well at the basis that is known), added up per account. It
 * depends on the lots and the prices only, not on Balances, so Balances can
 * use it.
 */
final class HoldingsValue
{
    public function __construct(
        private readonly Lots $lots,
        private readonly Prices $prices,
    ) {}

    /**
     * Each account's holdings value on the day, by account id; accounts that
     * hold nothing then are left out. Nothing is worked out when there is no
     * investment activity at all.
     *
     * @return array<int, Money>
     */
    public function byAccount(string $date): array
    {
        return $this->byAccountOn([$date])[$date];
    }

    /**
     * The same for several days at once (the net-worth report's month ends),
     * with the prices and scales read once and the activity replayed once.
     *
     * @param  list<string>  $dates
     * @return array<string, array<int, Money>> by day, then by account id
     */
    public function byAccountOn(array $dates): array
    {
        if (! DB::table('investment_activities')->exists()) {
            return array_fill_keys($dates, []);
        }

        $history = $this->prices->history();
        $scales = DB::table('securities')->pluck('scale', 'id')->map(static fn (mixed $s): int => (int) $s)->all();
        $out = [];

        // One replay for all the days (Lots::openOnEach(); plan step 13, decision (sss)).
        foreach ($this->lots->openOnEach(array_values($dates)) as $date => $result) {
            $out[$date] = $this->values((string) $date, $result, $history, $scales);
        }

        return $out;
    }

    /**
     * @param  array<int, int>  $scales
     * @return array<int, Money>
     */
    private function values(string $date, ReplayResult $result, PriceHistory $history, array $scales): array
    {
        $values = [];

        foreach ($result->openLots() as $lots) {
            $first = $lots[0];
            $security = (int) $first->securityId;
            $value = HoldingValue::of($lots, $scales[$security] ?? $first->quantityOpen->scale(), $history->on($security, $date), $date);

            if (! $value->quantity->isPositive()) {
                continue;
            }

            $account = (int) $first->accountId;
            $values[$account] = ($values[$account] ?? Money::zero())->plus($value->value);
        }

        return $values;
    }
}
