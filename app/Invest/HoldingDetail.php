<?php

namespace App\Invest;

use App\Models\Account;
use App\Models\Security;
use App\Money\Money;
use App\Money\Price;
use App\Plan\PlanChart;
use App\Support\Month;
use App\Support\Show;
use Illuminate\Support\Facades\DB;

/**
 * One holding: a security in one investment account, on a day (Keep 0.5, plan
 * section I's "A holding"; mockups holding-lots and holding-average): the
 * whole holding's figures, each open lot with its basis, its own value, gain
 * and the term if sold on the day, how the account's sales take its lots, its
 * value at each month end before the day, and its activity.
 *
 * Nothing here works out a figure of its own. The open lots are the replay's
 * as they stood at the end of the day ({@see Lots::openOn()}); the holding's
 * value, basis and gain are {@see HoldingValue::of()} with the latest stored
 * price on or before the day; a lot's own value is that price's
 * {@see Price::valueOf()} of its quantity, rounded once to the cent,
 * so the lots can differ from the holding by a cent (plan section F); the term
 * is {@see HoldingPeriod}'s. For a fund at average cost, a lot's basis is its
 * share of the pool, as the replay leaves it.
 */
final class HoldingDetail
{
    /** The month ends the value table and chart go back over, the day itself included. */
    public const MONTHS = 12;

    public function __construct(
        private readonly Lots $lots,
        private readonly Prices $prices,
    ) {}

    /** Whether the account has any activity in the security (or a symbol change names it). */
    public static function exists(int $accountId, int $securityId): bool
    {
        return DB::table('investment_activities')
            ->where('account_id', $accountId)
            ->where(fn ($q) => $q->where('security_id', $securityId)->orWhere('other_security_id', $securityId))
            ->exists();
    }

    /**
     * @return array{
     *   date: string,
     *   symbol: string,
     *   name: string,
     *   value: HoldingValue,
     *   lots: list<array{lot: Lot, origin: string, value: ?Money, gain: ?Money, term: Term, anniversary: string}>,
     *   method: LotMethod,
     *   fixed_on: ?string,
     *   chosen_sales: list<string>,
     *   months: list<array{date: string, value: HoldingValue}>,
     *   activity: list<object>,
     * }
     */
    public function of(Account $account, Security $security, string $date): array
    {
        $history = $this->prices->history();
        $key = Replay::key($account->id, $security->id);
        $open = $this->lots->openOn($date)->openLots()[$key] ?? [];
        $price = $history->on($security->id, $date);
        $names = Securities::namesOn($security->id, $date);
        $origins = DB::table('investment_activities')
            ->whereIn('id', array_map(static fn (Lot $lot): int => (int) $lot->originActivityId, $open))
            ->get(['id', 'account_id', 'kind', 'date'])->keyBy('id');
        $accounts = Account::query()->pluck('name', 'id')->all();

        $lots = [];
        foreach ($open as $lot) {
            $lotValue = $price === null ? null : $price['price']->valueOf($lot->quantityOpen);
            $lots[] = [
                'lot' => $lot,
                'origin' => self::origin($origins[(int) $lot->originActivityId] ?? null, $account->id, $accounts),
                'value' => $lotValue,
                'gain' => $lotValue === null || $lot->basisOpen === null ? null : $lotValue->minus($lot->basisOpen),
                'term' => HoldingPeriod::term($lot->acquiredOn, $date),
                'anniversary' => HoldingPeriod::anniversary($lot->acquiredOn),
            ];
        }

        return [
            'date' => $date,
            'symbol' => $names['symbol'],
            'name' => $names['name'],
            'value' => HoldingValue::of($open, $security->scale, $price, $date),
            'lots' => $lots,
            'method' => HoldingMethods::of($account->id, $security->id),
            'fixed_on' => self::firstSale($account->id, $security->id),
            'chosen_sales' => self::chosenSales($account->id, $security->id),
            'months' => $this->months($account, $security, $date, $history),
            'activity' => self::activity($account->id, $security->id),
        ];
    }

    /**
     * The value over time as one of Plan's line charts ({@see PlanChart}): the
     * value at each point, and the open basis as the second, dotted line when
     * every point's basis is known. Null with fewer than two points.
     *
     * @param  array<string, mixed>  $holding  what of() returned
     * @return array<string, mixed>|null
     */
    public static function chart(array $holding, Account $account): ?array
    {
        $months = $holding['months'];

        if (count($months) < 2) {
            return null;
        }

        $points = [];
        $basis = [];
        $desc = [];

        foreach ($months as $i => $m) {
            $v = $m['value'];
            $label = $i === count($months) - 1 && $m['date'] !== Month::last(Month::of($m['date']))->format('Y-m-d') ? Show::monthDay($m['date']) : Month::first(Month::of($m['date']))->format('M');
            $points[] = ['label' => $label, 'value' => $v->value, 'title' => Show::shortDay($m['date']).': '.$v->value->format()];
            $basis[] = $v->basisOpen;
            $desc[] = Show::shortDay($m['date']).': '.$v->value->format();
        }

        $first = $months[0];
        $last = $months[count($months) - 1];
        $title = sprintf('%s in %s: worth %s on %s, from %s on %s.', $holding['symbol'], $account->name, $last['value']->value->format(), Show::shortDay($last['date']), $first['value']->value->format(), Show::shortDay($first['date']));
        $second = in_array(null, $basis, true) ? null : $basis;

        return PlanChart::line($points, null, null, $title, implode('; ', $desc), [Show::shortDay($first['date']), Show::shortDay($last['date'])], $second) + ['basis' => $second !== null];
    }

    /**
     * The holding at each month end before the day, and on the day itself
     * (the last point), from the month of its first activity or the last
     * twelve, whichever is shorter. A month end with nothing held shows a
     * quantity of zero.
     *
     * @return list<array{date: string, value: HoldingValue}>
     */
    private function months(Account $account, Security $security, string $date, PriceHistory $history): array
    {
        $first = (string) DB::table('investment_activities')
            ->where('account_id', $account->id)
            ->where(fn ($q) => $q->where('security_id', $security->id)->orWhere('other_security_id', $security->id))
            ->min('date');
        $first = substr($first, 0, 7);
        $month = Month::of($date);
        $start = max($first, Month::add($month, -(self::MONTHS - 1)));
        $days = [];

        if ($first !== '' && $start <= $month) {
            foreach (Month::range($start, $month) as $m) {
                $days[] = $m === $month ? $date : Month::last($m)->format('Y-m-d');
            }
        }

        $key = Replay::key($account->id, $security->id);
        $points = [];

        // One replay for every point (Lots::openOnEach(); plan step 13, decision (sss)).
        $results = $this->lots->openOnEach($days);

        foreach ($days as $day) {
            $open = $results[$day]->openLots()[$key] ?? [];
            $points[] = ['date' => $day, 'value' => HoldingValue::of($open, $security->scale, $history->on($security->id, $day), $day)];
        }

        return $points;
    }

    /** The day of the holding's first sale piece in the account, which fixed its method; null before any. */
    private static function firstSale(int $accountId, int $securityId): ?string
    {
        $day = DB::table('sale_pieces')
            ->join('investment_activities', 'investment_activities.id', '=', 'sale_pieces.sale_activity_id')
            ->where('investment_activities.account_id', $accountId)
            ->where('investment_activities.security_id', $securityId)
            ->min('sale_pieces.sold_on');

        return $day === null ? null : substr((string) $day, 0, 10);
    }

    /**
     * The days of the sales of the holding whose lots were chosen.
     *
     * @return list<string>
     */
    private static function chosenSales(int $accountId, int $securityId): array
    {
        return DB::table('investment_activities')
            ->where('account_id', $accountId)
            ->where('security_id', $securityId)
            ->whereIn('id', DB::table('lot_picks')->select('sale_activity_id'))
            ->orderBy('date')->orderBy('id')
            ->pluck('date')
            ->map(static fn (mixed $d): string => substr((string) $d, 0, 10))
            ->unique()->values()->all();
    }

    /**
     * The holding's activity in the account, oldest first: every activity
     * there that names the security (the coin given or got in a trade
     * included), as the Activity list's rows read them.
     *
     * @return list<object>
     */
    private static function activity(int $accountId, int $securityId): array
    {
        return DB::table('investment_activities')
            ->where('account_id', $accountId)
            ->where(fn ($q) => $q->where('security_id', $securityId)->orWhere('other_security_id', $securityId))
            ->orderBy('date')->orderBy('id')
            ->get()->all();
    }

    /**
     * Where a lot came from, in a few words: "Bought", "Opening position,
     * entered Oct 31, 2025", "Moved in from Coin exchange".
     *
     * @param  array<int, string>  $accounts
     */
    private static function origin(?object $activity, int $accountId, array $accounts): string
    {
        if ($activity === null) {
            return '';
        }

        $words = match (ActivityKind::from((string) $activity->kind)) {
            ActivityKind::Opening => 'Opening position, entered '.Show::shortDay(substr((string) $activity->date, 0, 10)),
            ActivityKind::Buy => 'Bought',
            ActivityKind::ReinvestedDividend => 'Reinvested dividend',
            ActivityKind::Received => 'Received',
            ActivityKind::Trade => 'Got in a trade',
            default => ActivityKind::from((string) $activity->kind)->label(),
        };

        if ((int) $activity->account_id !== $accountId) {
            $words .= '; moved in from '.($accounts[(int) $activity->account_id] ?? 'another account');
        }

        return $words;
    }
}
