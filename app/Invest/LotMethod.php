<?php

namespace App\Invest;

/**
 * How a sale takes lots, per security per account (Keep 0.5, plan decision
 * Y6). First in, first out is the default and needs no stored row. With
 * chosen lots a sale names its lots (a sale imported from a file starts as
 * first in, first out and can be changed afterwards). Average cost is for
 * funds and exchange-traded funds only: the account's open lots of the fund
 * share one basis per unit. Keep's own rule, not a tax rule: the method is
 * fixed after the first sale in that account.
 */
enum LotMethod: string
{
    case Fifo = 'fifo';
    case Chosen = 'chosen';
    case Average = 'average';
}
