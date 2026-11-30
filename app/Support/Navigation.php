<?php

namespace App\Support;

/**
 * The sidebar: the destinations, then Settings apart (mockup question KM3:
 * Accounts, Imports and Categories are tabs under Spending). Plan and Taxes
 * leave it until they are built (Keep 0.3, plan decision W12); their
 * addresses answer with a "not built yet" page. Each item is a named route and
 * the route names that mark it as the current page.
 */
class Navigation
{
    /**
     * The destinations, in display order: Home, Spending and Budget.
     *
     * @return list<array{label: string, route: string, current: list<string>}>
     */
    public function destinations(): array
    {
        return [
            ['label' => 'Home', 'route' => 'home', 'current' => ['home']],
            ['label' => 'Spending', 'route' => 'spending', 'current' => ['spending', 'spending.*', 'accounts.*', 'imports.*', 'categories.*', 'transactions.*', 'transfers.*', 'rules.*', 'subscriptions', 'reports.*']],
            ['label' => 'Budget', 'route' => 'budget', 'current' => ['budget', 'budget.*', 'bills.*', 'recurring.*']],
        ];
    }

    /**
     * Settings sits apart from the destinations. Its own page lists the
     * shared platform's settings pages, which count as Settings too.
     *
     * @return array{label: string, route: string, current: list<string>}
     */
    public function settings(): array
    {
        return ['label' => 'Settings', 'route' => 'settings', 'current' => ['settings', 'settings.*', 'general.*', 'security.*', 'appearance.*', 'branding.*', 'export.*', 'backups.*', 'updates.*', 'about.*']];
    }

    /**
     * Every sidebar item in display order: the destinations, then Settings.
     *
     * @return list<array{label: string, route: string, current: list<string>}>
     */
    public function all(): array
    {
        return [...$this->destinations(), $this->settings()];
    }
}
