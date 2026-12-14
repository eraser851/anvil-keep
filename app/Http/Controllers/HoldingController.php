<?php

namespace App\Http\Controllers;

use App\Invest\HoldingDetail;
use App\Models\Account;
use App\Models\Security;
use App\Support\DateOnly;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Plan › Investments › Holdings › one holding (Keep 0.5, plan section I, "A
 * holding"; mockups holding-lots and holding-average): a security in one
 * investment account on a day, linked from each row of Holdings. Every figure
 * is {@see HoldingDetail}'s; the lots' note links to "How Keep works out gains".
 */
class HoldingController extends Controller
{
    public function __construct(private readonly HoldingDetail $detail) {}

    public function show(Request $request, Account $account, Security $security): View|RedirectResponse
    {
        abort_unless($account->kind->isInvestment() && HoldingDetail::exists($account->id, $security->id), 404);

        $date = $request->query('date');

        if ($date === null || $date === '') {
            $date = DateOnly::today()->format('Y-m-d');
        } elseif (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            return redirect()->route('plan.investments.holding', [$account, $security])
                ->withErrors(['date' => 'Enter a real date, such as 2026-10-31.'])->withInput(['date' => is_string($date) ? $date : '']);
        }

        $holding = $this->detail->of($account, $security, $date);

        return view('investments.holdings.show', [
            'account' => $account,
            'security' => $security,
            'holding' => $holding,
            'date' => $date,
            'rows' => InvestmentActivityController::listRows(collect($holding['activity'])),
            'chart' => HoldingDetail::chart($holding, $account),
        ]);
    }
}
