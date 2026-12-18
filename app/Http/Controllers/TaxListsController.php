<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksTaxYear;
use App\Invest\Gains;
use App\Invest\Term;
use App\Models\Account;
use App\Taxes\IncomeByCategory;
use App\Taxes\ManualItemService;
use App\Taxes\PackageData;
use App\Taxes\PurposeItems;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The lists the Year tab's totals link to (Keep 0.6, plan sections D, E and
 * F; mockups medical, charitable, gains, gains-empty): Medical (every item,
 * by paying account and by payee), Charitable giving (money given and gifts
 * not in money, by recipient), Money in by category, and the Gains tab
 * (0.5's summary for a tax year, read as it is). Each list adds up to the
 * figure that links to it, to the cent.
 */
class TaxListsController extends Controller
{
    use PicksTaxYear;

    public function medical(Request $request, PurposeItems $purposes): View
    {
        [$year, $years] = $this->taxYear($request);
        $medical = $purposes->medical($year);
        $account = is_scalar($request->query('account')) && ctype_digit((string) $request->query('account')) ? Account::query()->find((int) $request->query('account')) : null;
        $shown = $account === null ? $medical['items'] : $medical['items']->where('account_id', $account->id)->values();

        return view('taxes.medical', [
            'year' => $year,
            'years' => $years,
            'medical' => $medical,
            'account' => $account,
            'shown' => $shown,
            'shownTotal' => PurposeItems::sum($shown),
            'refs' => app(PackageData::class)->medicalRefs($year),
            'accounts' => Account::query()->pluck('name', 'id'),
        ]);
    }

    public function charitable(Request $request, PurposeItems $purposes): View
    {
        [$year, $years] = $this->taxYear($request);

        return view('taxes.charitable', [
            'year' => $year,
            'years' => $years,
            'charitable' => $purposes->charitable($year),
            'accounts' => Account::query()->pluck('name', 'id'),
            'canAdd' => ManualItemService::tags()->isNotEmpty(),
            'rows' => app(PackageData::class)->charitableRows($year),
        ]);
    }

    public function income(Request $request, IncomeByCategory $income): View
    {
        [$year, $years] = $this->taxYear($request);

        return view('taxes.income', [
            'year' => $year,
            'years' => $years,
            'income' => $income->year($year),
            'accounts' => Account::query()->pluck('name', 'id'),
        ]);
    }

    /**
     * The Gains tab (Z10, as corrected December 16): 0.5's summary for the
     * tax year, its pieces by term with their totals, and what it leaves out
     * listed apart (basis missing, a tax-advantaged account), with no
     * arithmetic of its own.
     */
    public function gains(Request $request, Gains $gains): View
    {
        $saleYears = $gains->years();
        [$year, $years] = $this->taxYear($request, $saleYears);
        $summary = $gains->summary((string) $year);
        $other = array_values(array_filter($saleYears, static fn (string $y): bool => (int) $y !== $year));

        return view('taxes.gains', [
            'year' => $year,
            'years' => $years,
            'summary' => $summary,
            'short' => array_values(array_filter($summary['counted'], static fn (array $r): bool => $r['piece']->term === Term::Short)),
            'long' => array_values(array_filter($summary['counted'], static fn (array $r): bool => $r['piece']->term === Term::Long)),
            'leftOut' => [...$summary['basis_missing'], ...$summary['tax_advantaged']],
            'otherYear' => $other === [] ? null : (int) $other[0],
            'refs' => app(PackageData::class)->gainRefs($year),
        ]);
    }
}
