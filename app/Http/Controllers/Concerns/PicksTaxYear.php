<?php

namespace App\Http\Controllers\Concerns;

use App\Support\DateOnly;
use App\Taxes\TaxYears;
use Illuminate\Http\Request;

/**
 * The Taxes tabs' year picker (Keep 0.6, plan section J): the year asked for
 * (or this year) and the years to offer, with it among them.
 */
trait PicksTaxYear
{
    /**
     * @param  list<int|string>  $more  more years to offer
     * @return array{0: int, 1: list<int>}
     */
    protected function taxYear(Request $request, array $more = []): array
    {
        $current = (int) DateOnly::today()->format('Y');
        $year = TaxYears::chosen($request->query('year'), $current);

        return [$year, TaxYears::with(app(TaxYears::class)->all($current, $more), $year)];
    }
}
