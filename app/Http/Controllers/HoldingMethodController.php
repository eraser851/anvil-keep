<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Invest\HoldingMethods;
use App\Invest\LotMethod;
use App\Models\Account;
use App\Models\Security;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "How sales take lots" on an investment account's edit page (Keep 0.5, plan
 * section D, step 8): each holding's method, which changes freely until the
 * holding's first sale in the account fixes it (App\Invest\HoldingMethods).
 */
class HoldingMethodController extends Controller
{
    use RefusesPlainly;

    public function __construct(private readonly HoldingMethods $methods) {}

    public function update(Request $request, Account $account): RedirectResponse
    {
        abort_unless($account->kind->isInvestment(), 404);
        $chosen = (array) $request->input('method', []);
        $back = redirect()->to(route('accounts.edit', $account).'#methods');

        return $this->orBack(function () use ($account, $chosen, $back): RedirectResponse {
            $changed = [];

            DB::transaction(function () use ($account, $chosen, &$changed): void {
                foreach ($chosen as $securityId => $value) {
                    $method = LotMethod::tryFrom((string) $value);
                    $security = Security::query()->find((int) $securityId);

                    if ($method === null || $security === null || HoldingMethods::of($account->id, $security->id) === $method) {
                        continue;
                    }

                    $this->methods->set($account, $security, $method);
                    $changed[] = $security->symbol;
                }
            });

            return $back->with('status', $changed === [] ? 'Nothing changed in how sales take lots.' : 'Saved how sales of '.implode(', ', $changed).' take lots.')
                ->with('status_detail', $changed === [] ? null : 'The lots were worked out again.');
        }, 'methods');
    }
}
