<?php

namespace App\Support;

/**
 * The sidebar: five destinations, then Settings. Each item is a named route.
 */
class Navigation
{
    /**
     * The five destinations, in display order.
     *
     * @return list<array{label: string, route: string}>
     */
    public function destinations(): array
    {
        return [
            ['label' => 'Home', 'route' => 'home'],
            ['label' => 'Spending', 'route' => 'spending'],
            ['label' => 'Budget', 'route' => 'budget'],
            ['label' => 'Plan', 'route' => 'plan'],
            ['label' => 'Taxes', 'route' => 'taxes'],
        ];
    }

    /**
     * Settings sits apart from the five destinations.
     *
     * @return array{label: string, route: string}
     */
    public function settings(): array
    {
        return ['label' => 'Settings', 'route' => 'settings'];
    }

    /**
     * Every sidebar item in display order: the five destinations, then Settings.
     *
     * @return list<array{label: string, route: string}>
     */
    public function all(): array
    {
        return [...$this->destinations(), $this->settings()];
    }
}
