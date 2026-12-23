<?php

namespace App\Support;

use Illuminate\Support\Facades\Gate;

/**
 * The sidebar: the destinations, then Settings apart (mockup question KM3:
 * Accounts, Imports and Categories are tabs under Spending). Taxes is out of
 * it until it is built (Keep 0.3, plan decision W12); its address answers
 * with a "not built yet" page. Plan returns in Keep 0.4 (X18) with three tabs:
 * Goals (the emergency-fund gauge at the top), Cash flow and Debt. Taxes
 * returns in Keep 0.6 with Year and Tags. Each item
 * is a named route, the route names that mark it as the current page, and its icon
 * in the shared set (Anvil\Ui\Icon): a card for Spending, a circle cut in shares for
 * Budget, a line that climbs for Plan, and a form for Taxes. The icon is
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
            ['label' => 'Spending', 'icon' => 'spending', 'route' => 'spending', 'current' => ['spending', 'spending.*', 'accounts.*', 'imports.*', 'categories.*', 'transactions.*', 'transfers.*', 'rules.*', 'subscriptions', 'reports.*']],
            ['label' => 'Budget', 'icon' => 'budget', 'route' => 'budget', 'current' => ['budget', 'budget.*', 'bills.*', 'recurring.*', 'planned.*']],
            ['label' => 'Plan', 'icon' => 'plan', 'route' => 'plan', 'current' => ['plan', 'plan.*', 'goals.*', 'gauge', 'gauge.*', 'cash-flow', 'cash-flow.*']],
            ['label' => 'Taxes', 'icon' => 'taxes', 'route' => 'taxes', 'current' => ['taxes', 'taxes.*']],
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
        return ['label' => 'Settings', 'icon' => 'settings', 'route' => 'settings', 'current' => ['settings', 'settings.*', 'people.*', 'general.*', 'security.*', 'passphrase.*', 'appearance.*', 'branding.*', 'export.*', 'backups.*', 'updates.*', 'about.*']];
    }

    /**
     * The Settings pages this person may open, in the order of the list above
     * each of them (Keep 0.7, mockup people). The gates are those of the pages.
     *
     * @return list<array{label: string, route: string, current: string}>
     */
    public function settingsPages(): array
    {
        $pages = [
            ['label' => 'General', 'route' => 'general.edit', 'current' => 'general.*', 'gate' => 'manage-general'],
            ['label' => 'Appearance', 'route' => 'appearance.edit', 'current' => 'appearance.*', 'gate' => null],
            ['label' => 'Household', 'route' => 'branding.edit', 'current' => 'branding.*', 'gate' => 'manage-branding'],
            ['label' => 'People', 'route' => 'people.index', 'current' => 'people.*', 'gate' => 'manage-household'],
            ['label' => 'Security', 'route' => 'security.edit', 'current' => 'security.*', 'gate' => 'manage-security'],
            ['label' => 'Documents passphrase', 'route' => 'passphrase.show', 'current' => 'passphrase.*', 'gate' => 'manage-household'],
            ['label' => 'Backups', 'route' => 'backups.show', 'current' => 'backups.*', 'gate' => 'manage-backups'],
            ['label' => 'Updates', 'route' => 'updates.show', 'current' => 'updates.*', 'gate' => 'manage-updates'],
            ['label' => 'Export', 'route' => 'export.show', 'current' => 'export.*', 'gate' => 'manage-export'],
            ['label' => 'About', 'route' => 'about.show', 'current' => 'about.*', 'gate' => null],
        ];

        return array_values(array_map(
            static fn (array $page): array => array_diff_key($page, ['gate' => null]),
            array_filter($pages, static fn (array $page): bool => $page['gate'] === null || Gate::allows($page['gate'])),
        ));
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
