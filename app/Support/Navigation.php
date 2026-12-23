<?php

namespace App\Support;

/**
 * The sidebar: the destinations, then Settings apart (mockup question KM3:
 * Accounts, Imports and Categories are tabs under Spending). Taxes is out of
 * it until it is built (Keep 0.3, plan decision W12); its address answers
 * with a "not built yet" page. Plan returns in Keep 0.4 (X18) with three tabs:
 * Goals (the emergency-fund gauge at the top), Cash flow and Debt. Taxes
 * returns in Keep 0.6 with Year and Tags. Each item
 * is a named route, the route names that mark it as the current page, and its icon
 * in the shared set (Anvil\Ui\Icon): a list for Spending, boxes for Budget's
 * categories, bars for Plan, and a page of records for Taxes. The icon is
 * decoration; the word beside it is the link's name.
 */
class Navigation
{
    /**
     * The destinations, in display order: Home, Spending, Budget, Plan and Taxes.
     *
     * @return list<array{label: string, icon: string, route: string, current: list<string>}>
     */
    public function destinations(): array
    {
        return [
            ['label' => 'Home', 'icon' => 'home', 'route' => 'home', 'current' => ['home']],
            ['label' => 'Spending', 'icon' => 'accounts', 'route' => 'spending', 'current' => ['spending', 'spending.*', 'accounts.*', 'imports.*', 'categories.*', 'transactions.*', 'transfers.*', 'rules.*', 'subscriptions', 'reports.*']],
            ['label' => 'Budget', 'icon' => 'design', 'route' => 'budget', 'current' => ['budget', 'budget.*', 'bills.*', 'recurring.*', 'planned.*']],
            ['label' => 'Plan', 'icon' => 'reports', 'route' => 'plan', 'current' => ['plan', 'plan.*', 'goals.*', 'gauge', 'gauge.*', 'cash-flow', 'cash-flow.*']],
            ['label' => 'Taxes', 'icon' => 'journal', 'route' => 'taxes', 'current' => ['taxes', 'taxes.*']],
        ];
    }

    /**
     * Settings sits apart from the destinations. Its own page lists the
     * shared platform's settings pages, which count as Settings too.
     *
     * @return array{label: string, icon: string, route: string, current: list<string>}
     */
    public function settings(): array
    {
        return ['label' => 'Settings', 'icon' => 'settings', 'route' => 'settings', 'current' => ['settings', 'settings.*', 'general.*', 'security.*', 'appearance.*', 'branding.*', 'export.*', 'backups.*', 'updates.*', 'about.*']];
    }

    /**
     * Every sidebar item in display order: the destinations, then Settings.
     *
     * @return list<array{label: string, icon: string, route: string, current: list<string>}>
     */
    public function all(): array
    {
        return [...$this->destinations(), $this->settings()];
    }
}
