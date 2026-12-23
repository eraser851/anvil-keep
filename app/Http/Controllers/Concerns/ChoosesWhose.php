<?php

namespace App\Http\Controllers\Concerns;

use App\People\Whose;
use App\People\WhoseList;
use Illuminate\Http\Request;

/**
 * For the pages with a "Whose accounts" choice (Keep 0.7, plan section B, H6;
 * mockups accounts-whose and accounts-whose-luis): Accounts, Home, Spending
 * and its export, and Reports. The choice is in the address (?whose=shared),
 * so a page can be linked and printed; anything that isn't one is Everyone.
 */
trait ChoosesWhose
{
    /**
     * For the view: the choice, the choices to offer (none in a household of
     * one), and what a link to another such page carries along.
     *
     * @return array{whose: Whose, whoseChoices: list<Whose>, whoseQuery: array<string, string>}
     */
    protected function whose(Request $request): array
    {
        $list = app(WhoseList::class);
        $asked = $request->query('whose');
        $offered = $list->offered();
        $whose = $offered && is_string($asked) ? $list->find($asked) : Whose::everyone();

        return ['whose' => $whose, 'whoseChoices' => $offered ? $list->all() : [], 'whoseQuery' => $whose->isEveryone() ? [] : ['whose' => $whose->key]];
    }
}
