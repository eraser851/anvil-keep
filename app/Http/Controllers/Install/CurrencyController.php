<?php

namespace App\Http\Controllers\Install;

use Anvil\Platform\Install\Wizard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Install\CurrencyRequest;
use App\Install\CurrencyStep;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Keep's own setup step at /install/currency: the install's one currency (see
 * CurrencyStep). Like every step of the shared wizard, it keeps its answers in
 * the wizard's session and goes on to the next step; the routes keep it in
 * order (install.step:currency).
 */
class CurrencyController extends Controller
{
    public function show(Request $request): View
    {
        $saved = Wizard::for($request)->data('currency') ?? [];

        return view('install.currency', [
            'choices' => CurrencyStep::CHOICES,
            'selected' => (string) old('currency', $saved['currency'] ?? CurrencyStep::DEFAULT),
        ]);
    }

    public function store(CurrencyRequest $request): RedirectResponse
    {
        Wizard::for($request)->remember('currency', ['currency' => $request->validated('currency')]);

        return redirect()->route(Wizard::route(Wizard::next('currency')));
    }
}
