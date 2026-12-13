<?php

namespace App\Invest;

use Brick\Math\BigRational;

/**
 * What a replay works out (App\Invest\Replay): every lot made, in the order
 * made (closed ones with nothing open), every sale piece in the order made,
 * the fractions a split dropped, and the received coins (listed apart, not
 * income in Keep's totals).
 */
final readonly class ReplayResult
{
    /**
     * @param  list<Lot>  $lots
     * @param  list<SalePiece>  $pieces
     * @param  list<array{activity: int|string, origin: int|string, dropped: BigRational}>  $dropped
     * @param  list<Activity>  $received
     */
    public function __construct(
        public array $lots,
        public array $pieces,
        public array $dropped,
        public array $received,
    ) {}

    /**
     * The open lots, by holding ({@see Replay::key()}), first in, first out.
     *
     * @return array<string, list<Lot>>
     */
    public function openLots(): array
    {
        $open = [];

        foreach ($this->lots as $lot) {
            if ($lot->isOpen()) {
                $open[Replay::key($lot->accountId, $lot->securityId)][] = $lot;
            }
        }

        foreach ($open as &$lots) {
            usort($lots, static fn (Lot $x, Lot $y): int => [$x->acquiredOn, $x->sequence] <=> [$y->acquiredOn, $y->sequence]);
        }
        unset($lots);

        return $open;
    }
}
