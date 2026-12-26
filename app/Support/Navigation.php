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
     * The Settings pages this person may open, in the order Settings lists them
     * (the UI audit of December 25, 2026), each with a line on what is there.
     * The gates are those of the pages. Imports is Spending's page: Settings leads
     * to the one setting on it, whether each new payee is tidied.
     *
     * @return list<array{label: string, href: string, about: string}>
     */
    public function settingsPages(): array
    {
        $pages = [
            ['General', route('general.edit'), 'The time zone.', 'manage-general'],
            ['Appearance', route('appearance.edit'), 'Theme, light or dark, and fonts.', null],
            ['Household', route('branding.edit'), 'Name, logo and accent color.', 'manage-branding'],
            ['People', route('people.index'), 'Who can sign in, and what each may see and change.', 'manage-household'],
            ['Security', route('security.edit'), 'The app lock: asks for your password after a time without use.', 'manage-security'],
            ['Documents passphrase', route('passphrase.show'), 'For opening tax documents and attached files.', 'manage-household'],
            ['Backups', route('backups.show'), 'Encrypted copies of everything in Keep.', 'manage-backups'],
            ['Imports', route('imports.index').'#payees-title', 'Cleans up the bank\'s text.', null],
            ['Updates', route('updates.show'), 'Install a newer version of the desktop app.', 'manage-updates'],
            ['Export', route('export.show'), 'Everything in this install as one ZIP file.', 'manage-export'],
            ['About', route('about.show'), 'This version, its license and its source code.', null],
        ];

        return array_values(array_map(
            static fn (array $page): array => ['label' => $page[0], 'href' => $page[1], 'about' => $page[2]],
            array_filter($pages, static fn (array $page): bool => $page[3] === null || Gate::allows($page[3])),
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
