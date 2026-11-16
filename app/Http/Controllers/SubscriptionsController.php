<?php

namespace App\Http\Controllers;

use App\Recurring\RecurringService;
use App\Support\DateOnly;
use Illuminate\Contracts\View\View;

/**
 * Spending › Subscriptions (Keep 0.2, plan decision V9; mockup question VM9):
 * each active subscription with its cost a month and a year, exact by its
 * rhythm; the totals; a price rise, your own Review flag, and one not seen
 * yet. Keep doesn't guess what you use. Cancelled ones are folded below and
 * not counted.
 */
class SubscriptionsController extends Controller
{
    public function __invoke(RecurringService $recurring): View
    {
        $today = DateOnly::today();

        return view('spending.subscriptions', [
            'subscriptions' => $recurring->subscriptions($today),
            'proposals' => count(array_filter($recurring->proposals($today), fn ($p): bool => $p->kind === 'subscription')),
        ]);
    }
}
