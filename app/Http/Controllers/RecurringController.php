<?php

namespace App\Http\Controllers;

use App\Models\RecurringItem;
use App\Models\Transaction;
use App\Recurring\Detector;
use App\Recurring\RecurringService;
use App\Recurring\Rhythm;
use App\Support\DateOnly;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * What repeats (Keep 0.2, plan decision V8; mockup questions VM6 to VM8):
 * detection's proposals, each confirmed or dismissed on its own (no "confirm
 * all"); a dismissed one is not offered again. Linked from Bills and from
 * Subscriptions.
 */
class RecurringController extends Controller
{
    public function __construct(
        private readonly RecurringService $recurring,
        private readonly Detector $detector,
    ) {}

    public function index(): View
    {
        $today = DateOnly::today();
        $analysis = $this->detector->analyze($today);

        return view('bills.repeats', [
            'proposals' => $this->recurring->proposals($today, $analysis),
            'notProposed' => $analysis['not_proposed'],
            'confirmed' => RecurringItem::query()->orderBy('name')->get(),
            'looked' => Transaction::query()->whereBetween('date', [$today->subMonthsNoOverflow(Detector::MONTHS)->format('Y-m-d'), $today->format('Y-m-d')])->count(),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $data = $request->validate(['payee' => ['required', 'string', 'max:255'], 'direction' => ['required', 'in:in,out']]);
        $proposal = $this->recurring->proposal($data['payee'], $data['direction'], DateOnly::today());

        if ($proposal === null) {
            return redirect()->route('recurring.index')->withErrors(['form' => 'Keep no longer proposes that one. It may have been confirmed or dismissed already.']);
        }

        $item = $this->recurring->confirm($proposal);

        return redirect()->route('recurring.index')->with('status', "Confirmed {$item->name}: {$item->rhythm->label()}, next around ".$item->next_date?->format('M j').'.')
            ->with('status_detail', 'It is on the bill calendar now. Change its name or category on its page.');
    }

    public function dismiss(Request $request): RedirectResponse
    {
        $data = $request->validate(['payee' => ['required', 'string', 'max:255'], 'direction' => ['required', 'in:in,out'], 'rhythm' => ['nullable', 'string']]);
        $this->recurring->dismiss($data['payee'], $data['direction'], Rhythm::tryFrom((string) ($data['rhythm'] ?? '')));

        return redirect()->route('recurring.index')->with('status', "Dismissed {$data['payee']}. Keep won't offer it again.");
    }
}
