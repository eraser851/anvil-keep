<?php

namespace App\Http\Controllers;

use App\Invest\Gains;
use App\Invest\Holdings;
use App\Invest\Term;
use App\Models\Account;
use App\Support\DateOnly;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Plan › Investments › Gains (Keep 0.5, plan section H and step 11; mockups
 * YM35 to YM40): realized gains piece by piece with filters and CSV, the
 * unrealized gains with the allocation table, the summary for a tax year,
 * and the received coins. Every figure is {@see Gains}' or {@see Holdings}'.
 * "How Keep works out gains" is step 14's page and isn't built here.
 */
class GainsController extends Controller
{
    public function __construct(private readonly Gains $gains) {}

    public function realized(Request $request): View
    {
        [$year, $accountId, $term] = $this->filters($request);
        $rows = $this->gains->pieces($year, $accountId, $term);

        return view('investments.gains.realized', [
            'rows' => $rows,
            'sales' => Gains::saleCount($rows),
            'any' => $this->gains->years() !== [],
            'years' => $this->gains->years(),
            'accounts' => Holdings::accounts(),
            'filters' => ['year' => $year, 'account' => $accountId, 'term' => $term?->value],
        ]);
    }

    public function unrealized(Request $request, Holdings $holdings): View|RedirectResponse
    {
        [$date, $accountId, $refused] = HoldingsController::filters($request, 'plan.investments.gains.unrealized');

        if ($refused !== null) {
            return $refused;
        }

        $on = $holdings->on($date, $accountId);

        return view('investments.gains.unrealized', [
            'on' => $on,
            'date' => $date,
            'account' => $accountId,
            'accounts' => Holdings::accounts(),
            // Allocation is of every investment account, whatever the filter.
            'allocation' => Holdings::allocation($accountId === null ? $on : $holdings->on($date)),
        ]);
    }

    public function summary(Request $request): View
    {
        $years = $this->gains->years();
        $year = self::year($request->query('year')) ?? ($years[0] ?? DateOnly::today()->format('Y'));

        return view('investments.gains.summary', [
            'summary' => $this->gains->summary($year),
            'years' => array_values(array_unique([...$years, $year])),
            'year' => $year,
        ]);
    }

    public function received(): View
    {
        return view('investments.gains.received', ['rows' => $this->gains->received()]);
    }

    /** The realized pieces as CSV, with the page's filters; or the summary's counted pieces for a year. */
    public function export(Request $request): Response
    {
        if ($request->query('summary') !== null && ($year = self::year($request->query('year'))) !== null) {
            $rows = $this->gains->summary($year)['counted'];
            $name = "keep-gains-summary-{$year}.csv";
        } else {
            [$year, $accountId, $term] = $this->filters($request);
            $rows = $this->gains->pieces($year, $accountId, $term);
            $name = 'keep-gains'.($year === null ? '' : '-'.$year).'.csv';
        }

        return response(Gains::csv($rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array{0: ?string, 1: ?int, 2: ?Term} */
    private function filters(Request $request): array
    {
        $account = $request->query('account');
        $accountId = is_scalar($account) && ctype_digit((string) $account) && Account::query()->whereKey((int) $account)->exists() ? (int) $account : null;
        $term = is_string($request->query('term')) ? Term::tryFrom((string) $request->query('term')) : null;

        return [self::year($request->query('year')), $accountId, $term];
    }

    private static function year(mixed $year): ?string
    {
        return is_string($year) && preg_match('/^\d{4}$/', $year) === 1 ? $year : null;
    }
}
