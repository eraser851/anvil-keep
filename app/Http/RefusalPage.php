<?php

namespace App\Http;

use App\People\People;
use App\People\RefusedByRole;
use App\People\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * "Viewers can look but not change" (Keep 0.7, plan section B; mockup
 * viewer-refused): the page a person gets where App\Http\Middleware\RefusesByRole
 * says no. It says which kind of thing the page changes, whom to ask, and
 * leads back to the part of Keep it belongs to.
 *
 * It never names the row that was asked for, and is the same whether there is
 * one or not: nothing was looked up.
 */
final class RefusalPage
{
    /** Route names => the part of Keep, what such a page changes, and the way back. The first that matches. */
    private const PLACES = [
        ['accounts.*', 'Spending', 'an account', 'Accounts', 'accounts.index'],
        ['reconcile.*|reconciliations.*', 'Spending', 'a reconciliation', 'Accounts', 'accounts.index'],
        ['transactions.*|transfers.*|spending.*', 'Spending', 'a transaction', 'Spending', 'spending'],
        ['categories.*', 'Spending', 'a category', 'Categories', 'categories.index'],
        ['imports.*', 'Spending', 'what is imported', 'Imports', 'imports.index'],
        ['rules.*', 'Spending', 'a rule', 'Rules', 'rules.index'],
        ['bills.*|planned.*|recurring.*', 'Budget', 'a bill', 'Bills', 'bills.index'],
        ['budget.*', 'Budget', 'the budget', 'Budget', 'budget'],
        ['goals.*', 'Plan', 'a goal', 'Goals', 'plan'],
        ['gauge.*', 'Plan', 'the emergency fund', 'the emergency fund', 'gauge'],
        ['cash-flow.*', 'Plan', 'the cash flow settings', 'Cash flow', 'cash-flow'],
        ['plan.debt.*', 'Plan', 'a debt or its plan', 'Debt', 'plan.debt'],
        ['plan.investments.*', 'Plan', 'the investments', 'Investments', 'plan.investments'],
        ['taxes.documents*', 'Taxes', 'a document', 'Documents', 'taxes.documents'],
        ['taxes.payments*', 'Taxes', 'a payment', 'Payments', 'taxes.payments'],
        ['taxes.*', 'Taxes', 'the tax records', 'Taxes', 'taxes'],
        ['people.*|passphrase.*|settings.*', 'Settings', 'the household\'s settings', 'Settings', 'settings'],
    ];

    public static function for(RefusedByRole $refused, Request $request): Response
    {
        [, $area, $changes, $back, $route] = self::place($request) ?? [null, 'Home', 'the household\'s records', 'Home', 'home'];
        $onlyOwner = $refused->mark === 'owner';
        $who = 'a '.($refused->role ?? Role::Viewer)->value;
        $names = app(People::class)->whoToAsk($onlyOwner);

        $why = match (true) {
            $onlyOwner => "You're signed in as {$who}, and this is only for the owner of this household's Keep.",
            $refused->mark === 'files' => "You're signed in as {$who}, so the files kept in the vault aren't open to you.",
            $request->isMethodSafe() => "You're signed in as {$who}, so this page, which changes {$changes}, isn't open to you.",
            default => "You're signed in as {$who}, so this, which changes {$changes}, wasn't done. Nothing was changed.",
        };

        return response()->view('errors.refused-by-role', [
            'area' => $area,
            'tab' => $area === 'Spending' ? $route : null,
            'title' => $onlyOwner ? 'Only for the owner' : 'Not open to viewers',
            'heading' => match (true) {
                $onlyOwner => 'The owner looks after this',
                $refused->mark === 'files' => 'Viewers can\'t open files',
                default => 'Viewers can look but not change',
            },
            'why' => $why,
            'ask' => $names === [] ? null : 'Ask '.self::or($names).' if '.($refused->mark === 'files' ? 'you need to see one.' : 'something needs changing.'),
            'back' => $back,
            'route' => $route,
        ], 403);
    }

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: string}|null */
    private static function place(Request $request): ?array
    {
        $name = (string) $request->route()?->getName();

        foreach (self::PLACES as $place) {
            if (Str::is(explode('|', $place[0]), $name)) {
                return $place;
            }
        }

        return null;
    }

    /**
     * "Dana Moreno or Luis Moreno".
     *
     * @param  non-empty-list<string>  $names
     */
    private static function or(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names).' or '.$last;
    }
}
