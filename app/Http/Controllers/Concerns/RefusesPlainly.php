<?php

namespace App\Http\Controllers\Concerns;

use App\Money\AmountException;
use App\Support\KeepException;
use Closure;
use Illuminate\Http\RedirectResponse;

/**
 * For Keep's forms: run an action through a domain service, and when the
 * service refuses (KeepException) or an amount can't be read
 * (AmountException), go back to the form with the reason, as it is written,
 * and what was typed. The reason goes under "form" unless a field is named.
 */
trait RefusesPlainly
{
    /**
     * @param  Closure(): RedirectResponse  $action
     */
    protected function orBack(Closure $action, string $field = 'form'): RedirectResponse
    {
        try {
            return $action();
        } catch (KeepException|AmountException $e) {
            return back()->withInput()->withErrors([$field => $e->getMessage()]);
        }
    }
}
