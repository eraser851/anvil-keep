<?php

namespace App\Invest;

/** A sale piece's holding period: short or long term (App\Invest\HoldingPeriod). */
enum Term: string
{
    case Short = 'short';
    case Long = 'long';
}
