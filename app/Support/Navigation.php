<?php

namespace App\Support;

/**
 * The sidebar: five destinations, then Settings apart (mockup question KM3:
 * Accounts, Imports and Categories are tabs under Spending, so the sidebar
 * stays the five destinations plus Settings). Each item is a named route and
 * the route names that mark it as the current page.
 */
class Navigation
{
    /**
     * The five destinations, in display order.
     *
     * @return list<array{label: string, route: string, current: list<string>}>
     */
    public function destinations(): array
    {
        return [
            ['label' => 'Home', 'route' => 'home', 'current' => ['home']],
            ['label' => 'Spending', 'route' => 'spending', 'current' => ['spending', 'spending.*', 'accounts.*', 'imports.*', 'categories.*', 'transactions.*', 'transfers.*', 'rules.*', 'subscriptions']],
            ['label' => 'Budget', 'route' => 'budget', 'current' => ['budget', 'budget.*', 'bills.*', 'recurring.*']],
            ['label' => 'Plan', 'route' => 'plan', 'current' => ['plan']],
            ['label' => 'Taxes', 'route' => 'taxes', 'current' => ['taxes']],
        ];
    }

    /**
     * Settings sits apart from the five destinations. Its own page lists the
     * shared platform's settings pages, which count as Settings too.
     *
     * @return array{label: string, route: string, current: list<string>}
     */
    public function settings(): array
    {
        return ['label' => 'Settings', 'route' => 'settings', 'current' => ['settings', 'settings.*', 'appearance.*', 'branding.*', 'export.*', 'backups.*', 'updates.*']];
    }

    /**
     * Every sidebar item in display order: the five destinations, then Settings.
     *
     * @return list<array{label: string, route: string, current: list<string>}>
     */
    public function all(): array
    {
        return [...$this->destinations(), $this->settings()];
    }
}
