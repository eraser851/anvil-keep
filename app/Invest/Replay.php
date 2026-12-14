<?php

namespace App\Invest;

use App\Money\Money;
use App\Money\Quantity;
use App\Support\KeepException;
use App\Support\Show;
use Brick\Math\BigRational;
use Closure;

/**
 * Works out lots and sale pieces by replaying activities in order (Keep 0.5,
 * plan sections C to E, decisions Y6 to Y9 and Y15). It reads no database and
 * writes none: App\Invest\Lots gives it the stored activities and stores what
 * it works out. Every quantity is exact (App\Money\Quantity) and every amount
 * whole cents; a figure worked out from a quantity is rounded once, half up
 * (away from zero), to the cent.
 *
 * The rules, as the plan states them (amended December 13, 2026):
 *
 * - Order: by date, then the kinds' order on one day (ActivityKind::dayOrder),
 *   then the order given (for stored activities, the order they were entered).
 * - A buy makes a lot with basis = cost + fee; a reinvested dividend one with
 *   basis = the amount; received coins one with basis = the value entered; an
 *   opening position one dated its acquired day, with its basis or "unknown".
 * - A sale's net proceeds = proceeds - fee. Lots are taken first in, first out
 *   (by acquired date, then the order they were made), or as the sale's
 *   chosen lots name them (picks decide whenever a sale has them; a sale
 *   without picks is first in, first out, as an imported sale starts).
 * - Part of a lot: its basis = the lot's open basis x quantity / the lot's open
 *   quantity, half up; the lot keeps the rest. A whole lot takes all its basis.
 * - A sale across lots: net proceeds shared by quantity in the order the lots
 *   are used, each half up, the last piece taking the remainder.
 * - Average cost (a fund or ETF set to it in an account): the account's lots of
 *   the fund share one pool. A sale's basis = pool x quantity / pool quantity,
 *   half up (all of it for the whole holding); the pool keeps the rest. The
 *   shares sold are the oldest first, for the pieces and their terms, and the
 *   sale's basis is shared across its pieces as proceeds are. Each open lot
 *   shows the pool shared by quantity, half up, oldest first, the newest
 *   taking the remainder. Chosen lots are refused for such a fund.
 * - A split: every open lot's quantity x new / old, exact at the scale; a part
 *   below the scale is dropped and listed. Basis and dates never change.
 * - Cash in lieu: a sale of the fraction at the cash paid, taken first in,
 *   first out (the earliest lot first: Keep's documented choice, no source
 *   says which lot), or from the pool for a fund at average cost.
 * - A symbol change moves no lot.
 * - A transfer between your own accounts is worked out at whichever half comes
 *   first: a network fee paid in the coin is a small sale at its dollar value,
 *   taken first (from the earliest lot); the rest moves first in, first out,
 *   each part keeping its origin, date and basis (its share of the lot's
 *   basis for a part). The fee is not added to what arrives, and what arrives
 *   must be what was sent less the fee.
 * - A trade (coin for coin) is a sale of the coin given at the dollar value
 *   less any fee, and a lot of the coin got with basis = the dollar value.
 * - Dividends, interest and stand-alone fees move no lot.
 *
 * Refused, with the reason in plain words (App\Support\KeepException): selling
 * more than is held, chosen lots that don't add up or name a lot that isn't
 * open, coin for coin without a dollar value, a network fee without a dollar
 * value, a split ratio of zero, a transfer without its other half or with a
 * different quantity arriving, a buy or sale without its amount.
 */
final class Replay
{
    /** @var array<string, array{account: int|string, security: int|string, lots: list<int>, pool: int|null}> */
    private array $holdings = [];

    /** @var list<array{account: int|string, security: int|string, origin: int|string, acquired: string, quantity_original: Quantity, quantity_open: Quantity, basis_original: int|null, basis_open: int|null, unknown: bool}> */
    private array $lots = [];

    /** @var list<SalePiece> */
    private array $pieces = [];

    /** @var list<array{activity: int|string, origin: int|string, dropped: BigRational}> */
    private array $dropped = [];

    /** @var list<Activity> */
    private array $received = [];

    /** @var array<int|string, Activity> */
    private array $byId = [];

    /** @var array<int|string, true> */
    private array $done = [];

    /**
     * @param  array<int|string, int>  $scales  each security's scale, by its id
     * @param  array<string, LotMethod>  $methods  the lot method of a security in an account, by {@see self::key()}; first in, first out when absent
     */
    public function __construct(
        private readonly array $scales,
        private readonly array $methods = [],
    ) {}

    /** The key of a holding: a security in an account. */
    public static function key(int|string $accountId, int|string $securityId): string
    {
        return $accountId.'|'.$securityId;
    }

    /**
     * Activities in the order the replay takes them.
     *
     * @param  iterable<Activity>  $activities  in the order they were entered
     * @return list<Activity>
     */
    public static function order(iterable $activities): array
    {
        $list = [];

        foreach ($activities as $activity) {
            $list[] = [$activity->date, $activity->kind->dayOrder(), count($list), $activity];
        }

        usort($list, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        return array_map(static fn (array $entry): Activity => $entry[3], $list);
    }

    /**
     * Replay activities from nothing. $afterEach, when given, is called after
     * each activity with the activity and this replay, so a test can read the
     * lots after every step ({@see self::openLots()}). The second half of a
     * transfer is called too, with nothing left to do.
     *
     * @param  iterable<Activity>  $activities  in the order they were entered
     * @param  (Closure(Activity, self): void)|null  $afterEach
     */
    public function run(iterable $activities, ?Closure $afterEach = null): ReplayResult
    {
        $ordered = self::order($activities);

        foreach ($ordered as $activity) {
            if (isset($this->byId[$activity->id])) {
                throw new KeepException("Two activities have the id {$activity->id}.");
            }

            $this->byId[$activity->id] = $activity;
        }

        foreach ($ordered as $activity) {
            if (! isset($this->done[$activity->id])) {
                $this->done[$activity->id] = true;
                $this->apply($activity);
            }

            if ($afterEach !== null) {
                $afterEach($activity, $this);
            }
        }

        return $this->result();
    }

    /**
     * What the replay has worked out so far: called from $afterEach, the lots
     * and pieces as they stand after that activity (Lots::openOnEach() takes
     * one at each day it is asked for, from one replay).
     */
    public function result(): ReplayResult
    {
        return new ReplayResult($this->allLots(), $this->pieces, $this->dropped, $this->received);
    }

    /**
     * The open lots of a security in an account as they stand, first in,
     * first out.
     *
     * @return list<Lot>
     */
    public function openLots(int|string $accountId, int|string $securityId): array
    {
        $key = self::key($accountId, $securityId);

        return array_map(fn (int $index): Lot => $this->lot($index), $this->open($key));
    }

    // ---------------------------------------------------------------------

    private function apply(Activity $a): void
    {
        switch ($a->kind) {
            case ActivityKind::Opening:
                if ($a->acquiredOn === null) {
                    throw $this->refuse($a, 'An opening position needs the day it was acquired.');
                }
                if (! $a->basisUnknown && $a->basisMinor === null) {
                    throw $this->refuse($a, 'An opening position needs its basis, or "unknown".');
                }
                $this->addLot($a->accountId, $this->security($a), $a->id, $a->acquiredOn, $this->quantity($a, $a->quantity), $a->basisUnknown ? null : $a->basisMinor);
                break;

            case ActivityKind::Buy:
                $this->addLot($a->accountId, $this->security($a), $a->id, $a->date, $this->quantity($a, $a->quantity), $this->amount($a) + ($a->feeMinor ?? 0));
                break;

            case ActivityKind::ReinvestedDividend:
                $this->addLot($a->accountId, $this->security($a), $a->id, $a->date, $this->quantity($a, $a->quantity), $this->amount($a));
                break;

            case ActivityKind::Received:
                if ($a->amountMinor === null) {
                    throw $this->refuse($a, 'Received coins need their value when received.');
                }
                $this->addLot($a->accountId, $this->security($a), $a->id, $a->date, $this->quantity($a, $a->quantity), $a->amountMinor);
                $this->received[] = $a;
                break;

            case ActivityKind::Sell:
                $this->sell($a, $a->accountId, $this->security($a), $this->quantity($a, $a->quantity), $this->amount($a) - ($a->feeMinor ?? 0), $a->picks);
                break;

            case ActivityKind::Trade:
                if ($a->amountMinor === null) {
                    throw $this->refuse($a, 'Coin for coin needs a dollar value.');
                }
                if ($a->otherSecurityId === null || $a->otherQuantity === null) {
                    throw $this->refuse($a, 'Coin for coin needs the coin got and how much of it.');
                }
                $this->sell($a, $a->accountId, $this->security($a), $this->quantity($a, $a->quantity), $a->amountMinor - ($a->feeMinor ?? 0), null);
                $this->addLot($a->accountId, $a->otherSecurityId, $a->id, $a->date, $this->quantityOf($a, $a->otherSecurityId, $a->otherQuantity), $a->amountMinor);
                break;

            case ActivityKind::Split:
                $this->split($a);
                break;

            case ActivityKind::CashInLieu:
                $this->sell($a, $a->accountId, $this->security($a), $this->quantity($a, $a->quantity), $this->amount($a), null);
                break;

            case ActivityKind::TransferOut:
            case ActivityKind::TransferIn:
                $this->transfer($a);
                break;

            case ActivityKind::SymbolChange:
            case ActivityKind::Dividend:
            case ActivityKind::Interest:
            case ActivityKind::Fee:
                break;
        }
    }

    private function split(Activity $a): void
    {
        if (($a->ratioNew ?? 0) < 1 || ($a->ratioOld ?? 0) < 1) {
            throw $this->refuse($a, 'A split needs a ratio of two whole numbers above zero, such as 4 for 1.');
        }

        $key = self::key($a->accountId, $this->security($a));

        foreach ($this->open($key) as $index) {
            [$kept, $dropped] = $this->lots[$index]['quantity_open']->split($a->ratioNew, (int) $a->ratioOld);

            if (! $dropped->isZero()) {
                $this->dropped[] = ['activity' => $a->id, 'origin' => $this->lots[$index]['origin'], 'dropped' => $dropped];
            }

            $this->lots[$index]['quantity_open'] = $kept;
        }

        $this->reallocate($key);
    }

    private function transfer(Activity $a): void
    {
        $peer = $a->peerActivityId === null ? null : ($this->byId[$a->peerActivityId] ?? null);

        if ($peer === null) {
            throw $this->refuse($a, 'A transfer between your own accounts needs its other half.');
        }

        $out = $a->kind === ActivityKind::TransferOut ? $a : $peer;
        $in = $a->kind === ActivityKind::TransferIn ? $a : $peer;

        if ($out->kind !== ActivityKind::TransferOut || $in->kind !== ActivityKind::TransferIn || $out->securityId !== $in->securityId) {
            throw $this->refuse($a, 'A transfer\'s two halves must be a transfer out and a transfer in of the same security.');
        }

        $this->done[$peer->id] = true;
        $security = $this->security($out);
        $sent = $this->quantity($out, $out->quantity);
        $fee = $out->feeQuantity === null ? Quantity::zero($sent->scale()) : $this->quantity($out, $out->feeQuantity);

        if ($fee->isPositive()) {
            if ($out->feeMinor === null) {
                throw $this->refuse($out, 'The network fee needs a dollar value.');
            }

            // A small sale of the fee coins at the fee's dollar value, from the earliest lot (Y9).
            $this->sell($out, $out->accountId, $security, $fee, $out->feeMinor, null);
        }

        $moving = $sent->minus($fee);

        if (! $moving->equals($this->quantity($in, $in->quantity))) {
            throw $this->refuse($in, sprintf('%s arrives, but %s was sent less a fee of %s.', $in->quantity, $sent, $fee));
        }

        foreach ($this->take($out, self::key($out->accountId, $security), $moving, null) as $part) {
            $this->addLot($in->accountId, $security, $part['origin'], $part['acquired'], $part['quantity'], $part['basis']);
        }
    }

    /**
     * A sale (or the coin given in a trade, cash in lieu, a network fee): its
     * pieces, with the net proceeds shared by quantity.
     *
     * @param  list<array{origin: int|string, quantity: string}>|null  $picks
     */
    private function sell(Activity $a, int|string $account, int|string $security, Quantity $quantity, int $net, ?array $picks): void
    {
        $left = Money::ofMinor($net);
        $parts = $this->take($a, self::key($account, $security), $quantity, $picks);
        $last = count($parts) - 1;

        foreach ($parts as $n => $part) {
            $proceeds = $n === $last ? $left : $part['quantity']->shareOf(Money::ofMinor($net), $quantity);
            $left = $left->minus($proceeds);

            $this->pieces[] = new SalePiece(
                saleActivityId: $a->id,
                saleKind: $a->kind,
                accountId: $account,
                securityId: $security,
                originActivityId: $part['origin'],
                quantity: $part['quantity'],
                proceeds: $proceeds,
                basis: $part['basis'] === null ? null : Money::ofMinor($part['basis']),
                acquiredOn: $part['acquired'],
                soldOn: $a->date,
                term: HoldingPeriod::term($part['acquired'], $a->date),
            );
        }
    }

    /**
     * Takes a quantity out of a holding's open lots, first in, first out or by
     * picks, and returns the parts taken, each with its basis (its share of
     * the lot's, or of the pool's for average cost).
     *
     * @param  list<array{origin: int|string, quantity: string}>|null  $picks
     * @return list<array{origin: int|string, acquired: string, quantity: Quantity, basis: int|null}>
     */
    private function take(Activity $a, string $key, Quantity $quantity, ?array $picks): array
    {
        if (! $quantity->isPositive()) {
            throw $this->refuse($a, 'The quantity must be above zero.');
        }

        $average = $this->isAverage($key);
        $open = $this->open($key);
        $held = Quantity::sum(array_map(fn (int $i): Quantity => $this->lots[$i]['quantity_open'], $open), $quantity->scale());

        if ($quantity->compareTo($held) > 0) {
            throw $this->refuse($a, sprintf('%s is more than the %s held on %s.', $quantity, $held, self::day($a->date)));
        }

        // Which lots, and how much of each.
        $order = [];

        if ($picks !== null) {
            if ($average) {
                throw $this->refuse($a, 'A fund at average cost has no chosen lots.');
            }

            $sum = Quantity::zero($quantity->scale());
            $taken = [];

            foreach ($picks as $pick) {
                $want = Quantity::of($pick['quantity'], $quantity->scale());
                $sum = $sum->plus($want);

                foreach ($open as $i) {
                    if ($want->isZero()) {
                        break;
                    }
                    if ((string) $this->lots[$i]['origin'] !== (string) $pick['origin']) {
                        continue;
                    }
                    $free = $this->lots[$i]['quantity_open']->minus($taken[$i] ?? Quantity::zero($quantity->scale()));
                    $q = $free->min($want);
                    if ($q->isPositive()) {
                        $order[] = [$i, $q];
                        $taken[$i] = ($taken[$i] ?? Quantity::zero($quantity->scale()))->plus($q);
                        $want = $want->minus($q);
                    }
                }

                if ($want->isPositive()) {
                    throw $this->refuse($a, sprintf('The lot from activity %s doesn\'t hold the %s chosen from it.', $pick['origin'], $pick['quantity']));
                }
            }

            if (! $sum->equals($quantity)) {
                throw $this->refuse($a, sprintf('The chosen lots add up to %s, not the %s sold.', $sum, $quantity));
            }
        } else {
            $need = $quantity;

            foreach ($open as $i) {
                if ($need->isZero()) {
                    break;
                }
                $q = $this->lots[$i]['quantity_open']->min($need);
                $order[] = [$i, $q];
                $need = $need->minus($q);
            }
        }

        // The basis taken: the pool's share for average cost, else each part's share of its lot.
        $poolTaken = null;

        if ($average) {
            $pool = Money::ofMinor((int) $this->holdings[$key]['pool']);
            $poolTaken = $quantity->equals($held) ? $pool : $quantity->shareOf($pool, $held);
        }

        $parts = [];
        $poolLeft = $poolTaken;
        $last = count($order) - 1;

        foreach ($order as $n => [$i, $q]) {
            $lot = &$this->lots[$i];

            if ($average) {
                $basis = ($n === $last ? $poolLeft : $q->shareOf($poolTaken, $quantity))->minor();
                $poolLeft = $poolLeft->minus(Money::ofMinor($basis));
            } elseif ($lot['basis_open'] === null) {
                $basis = null;
            } else {
                $basis = $q->equals($lot['quantity_open']) ? $lot['basis_open'] : $q->shareOf(Money::ofMinor($lot['basis_open']), $lot['quantity_open'])->minor();
                $lot['basis_open'] -= $basis;
            }

            $parts[] = ['origin' => $lot['origin'], 'acquired' => $lot['acquired'], 'quantity' => $q, 'basis' => $basis];
            $lot['quantity_open'] = $lot['quantity_open']->minus($q);
            unset($lot);
        }

        if ($average) {
            $this->holdings[$key]['pool'] -= $poolTaken->minor();
            $this->reallocate($key);
        }

        return $parts;
    }

    private function addLot(int|string $account, int|string $security, int|string $origin, string $acquired, Quantity $quantity, ?int $basis): void
    {
        $key = self::key($account, $security);

        if (! $quantity->isPositive()) {
            throw new KeepException('A lot needs a quantity above zero.');
        }

        $this->holdings[$key] ??= ['account' => $account, 'security' => $security, 'lots' => [], 'pool' => null];

        if ($this->isAverage($key)) {
            if ($basis === null) {
                throw new KeepException('A fund at average cost needs every lot\'s basis; one of them is unknown.');
            }

            $this->holdings[$key]['pool'] = ($this->holdings[$key]['pool'] ?? 0) + $basis;
        }

        $this->lots[] = [
            'account' => $account,
            'security' => $security,
            'origin' => $origin,
            'acquired' => $acquired,
            'quantity_original' => $quantity,
            'quantity_open' => $quantity,
            'basis_original' => $basis,
            'basis_open' => $basis,
            'unknown' => $basis === null,
        ];
        $this->holdings[$key]['lots'][] = count($this->lots) - 1;

        $this->reallocate($key);
    }

    /** For average cost: the pool shared across the open lots by quantity, oldest first, the newest taking the remainder. */
    private function reallocate(string $key): void
    {
        if (! $this->isAverage($key) || ! isset($this->holdings[$key])) {
            return;
        }

        $open = $this->open($key);

        foreach ($this->holdings[$key]['lots'] as $i) {
            $this->lots[$i]['basis_open'] = 0;
        }

        if ($open === []) {
            return;
        }

        $scale = $this->lots[$open[0]]['quantity_open']->scale();
        $total = Quantity::sum(array_map(fn (int $i): Quantity => $this->lots[$i]['quantity_open'], $open), $scale);
        $pool = Money::ofMinor((int) $this->holdings[$key]['pool']);
        $left = $pool;
        $last = count($open) - 1;

        foreach ($open as $n => $i) {
            $share = $n === $last ? $left : $this->lots[$i]['quantity_open']->shareOf($pool, $total);
            $this->lots[$i]['basis_open'] = $share->minor();
            $left = $left->minus($share);
        }
    }

    /**
     * The indexes of a holding's open lots, by acquired date and then the order they were made.
     *
     * @return list<int>
     */
    private function open(string $key): array
    {
        $open = array_values(array_filter($this->holdings[$key]['lots'] ?? [], fn (int $i): bool => ! $this->lots[$i]['quantity_open']->isZero()));
        usort($open, fn (int $x, int $y): int => [$this->lots[$x]['acquired'], $x] <=> [$this->lots[$y]['acquired'], $y]);

        return $open;
    }

    private function isAverage(string $key): bool
    {
        return ($this->methods[$key] ?? LotMethod::Fifo) === LotMethod::Average;
    }

    /** @return list<Lot> every lot made, in the order made */
    private function allLots(): array
    {
        return array_map(fn (int $i): Lot => $this->lot($i), array_keys($this->lots));
    }

    private function lot(int $index): Lot
    {
        $l = $this->lots[$index];

        return new Lot(
            accountId: $l['account'],
            securityId: $l['security'],
            originActivityId: $l['origin'],
            acquiredOn: $l['acquired'],
            quantityOriginal: $l['quantity_original'],
            quantityOpen: $l['quantity_open'],
            basisOriginal: $l['basis_original'] === null ? null : Money::ofMinor($l['basis_original']),
            basisOpen: $l['basis_open'] === null ? null : Money::ofMinor($l['basis_open']),
            basisUnknown: $l['unknown'],
            sequence: $index,
        );
    }

    private function security(Activity $a): int|string
    {
        if ($a->securityId === null) {
            throw $this->refuse($a, 'This activity needs a security.');
        }

        return $a->securityId;
    }

    private function quantity(Activity $a, ?string $text): Quantity
    {
        return $this->quantityOf($a, $this->security($a), $text);
    }

    private function quantityOf(Activity $a, int|string $security, ?string $text): Quantity
    {
        if ($text === null) {
            throw $this->refuse($a, 'This activity needs a quantity.');
        }

        if (! isset($this->scales[$security])) {
            throw $this->refuse($a, "The security {$security} is not known.");
        }

        return Quantity::of($text, $this->scales[$security]);
    }

    private function amount(Activity $a): int
    {
        if ($a->amountMinor === null) {
            throw $this->refuse($a, 'This activity needs its amount.');
        }

        return $a->amountMinor;
    }

    /**
     * A refusal, with the activity's day as Keep's pages write days ("Sell on
     * Oct 20, 2026: ..."), since it is shown as it is on the activity form and
     * wherever a change is refused. It names the activity's id too (plan
     * step 10: the importer says which row of a file was refused).
     */
    private function refuse(Activity $a, string $reason): ActivityRefused
    {
        return new ActivityRefused(sprintf('%s on %s: %s', str_replace('_', ' ', ucfirst($a->kind->value)), self::day($a->date), $reason), $a->id);
    }

    /** "Oct 20, 2026"; a day the replay was given in another form stays as it was. */
    private static function day(string $date): string
    {
        try {
            return Show::shortDay($date);
        } catch (\InvalidArgumentException) {
            return $date;
        }
    }
}
