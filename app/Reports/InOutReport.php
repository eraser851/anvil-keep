<?php

namespace App\Reports;

use App\Money\Money;

/**
 * Money in and out by month (Keep 0.3, W8), transfers between your accounts
 * left out, each month's in and out as Spending's month adds them up.
 */
final class InOutReport
{
    public readonly Money $in;

    public readonly Money $out;

    public readonly Money $net;

    /**
     * @param  array<string, array{in: Money, out: Money, net: Money}>  $rows  by month
     */
    public function __construct(
        public readonly array $rows,
        public readonly ?string $partial,
    ) {
        $this->in = Money::sum(array_column($rows, 'in'));
        $this->out = Money::sum(array_column($rows, 'out'));
        $this->net = $this->in->minus($this->out);
    }

    public function isEmpty(): bool
    {
        foreach ($this->rows as $row) {
            if (! $row['in']->isZero() || ! $row['out']->isZero()) {
                return false;
            }
        }

        return true;
    }
}
