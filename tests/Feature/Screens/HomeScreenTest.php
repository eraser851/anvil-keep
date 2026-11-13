<?php

namespace Tests\Feature\Screens;

use Anvil\Platform\SettingsStore;
use App\Models\CategoryGroup;
use App\Models\User;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\TestCase;

/**
 * Home (plan item 9; mockup screens 1 and 2): today's balances and the four
 * tiles, with the mockups' figures to the cent; and, before any account
 * exists, the start panel instead of tiles of zeros (KM4).
 */
class HomeScreenTest extends TestCase
{
    use BuildsTheHousehold;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_before_any_account_home_explains_how_to_start(): void
    {
        $response = $this->get(route('home'))->assertOk();

        // Keep 0.2 (mockup home-first-run, VM17): the welcome, the first steps, and sample data below them.
        $response->assertSee('Welcome to Anvil Keep')
            ->assertSee('Start with the account you use most')
            ->assertSee('href="'.route('accounts.create').'"', false)
            ->assertSee('Add your first account')
            ->assertSee('href="'.route('imports.create').'"', false)
            ->assertSeeInOrder(['Add your first account', 'Import a statement', 'Look around first', 'Look around with sample data'])
            ->assertSee('action="'.route('sample.store').'"', false)
            ->assertSee('Keep never connects to your bank.')
            ->assertDontSee('What you own less what you owe')
            ->assertSee('Your data stays on this computer.');

        $this->assertSame(0, $this->xpath($this->htmlDocument($response->getContent()))->query('//section[contains(@class, "stat-strip")]')->length);
    }

    public function test_the_first_visit_adds_the_starter_categories_once(): void
    {
        $this->assertSame(0, CategoryGroup::query()->count());

        $this->get(route('home'))->assertOk();
        $this->assertSame(10, CategoryGroup::query()->count());

        $this->get(route('home'))->assertOk();
        $this->assertSame(10, CategoryGroup::query()->count());
    }

    public function test_the_owner_is_reminded_to_set_up_backups(): void
    {
        $owner = User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => 'not-a-real-password-1']);
        $this->actingAs($owner);

        $this->get(route('home'))->assertOk()->assertSee('Backups are not set up yet');
    }

    public function test_home_shows_the_households_balances_and_tiles_to_the_cent(): void
    {
        $this->buildTheHousehold();

        $response = $this->get(route('home'))->assertOk();

        $response->assertSeeInOrder([
            'Cash', '$25,015.48', 'Checking, savings and cash',
            'Credit cards', "\u{2212}\$1,602.97", 'Owed on 2 cards',
            'Net worth', '$11,953.20', 'You own $28,428.36 and owe $16,475.16',
        ]);
        // Keep 0.3 (WM13): what needs a category heads "What needs doing", before the figures.
        $response->assertSeeInOrder(['What needs doing', '4 transactions need a category', 'Cash', '$25,015.48']);

        $response->assertSeeInOrder([
            'Checking, savings and cash', '$25,015.48',
            'Everyday Checking', 'Northfield Credit Union · ending 4417 · last import today', '$4,218.36',
            'Joint Savings', '$12,650.00',
            'Emergency Fund', 'Lakeshore Bank · ending 1186 · last import today', '$8,005.12',
            'Wallet cash', '$142.00',
            'Credit cards', "\u{2212}\$1,602.97",
            'Travel Rewards Visa', "\u{2212}\$1,284.57",
            'Everyday Cash Mastercard', 'Pinecrest Card Services · ending 2290 · last import yesterday', "\u{2212}\$318.40",
            'Loans', "\u{2212}\$14,872.19",
            'Car loan', "\u{2212}\$14,872.19",
            'Other', '$3,412.88',
            'Health savings (HSA)', '$3,412.88',
        ]);

        $response->assertSee('Balances as of today, October 24, 2026.')
            ->assertSee('northfield-checking-oct-2026.csv</a> into Everyday Checking, today at 9:41 AM.', false)
            ->assertSee('<h1>Anvil Keep</h1>', false);

        // Archived accounts are left out of Home.
        $response->assertDontSee('College checking');

        // The promise is at the bottom once there are balances (KM5).
        $response->assertSeeInOrder(['All imports', 'Your data stays on this computer.']);
    }

    public function test_the_heading_is_the_households_name(): void
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Moreno household', 'address' => null]]);

        $this->get(route('home'))->assertOk()->assertSee('<h1>Moreno household</h1>', false)->assertSee('<title>Home · Anvil Keep</title>', false);
    }
}
