<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Keep 0.7's fixture extension, the household's people and whose each account
 * is (KEEP_0.7_PLAN.md, sections B and G, order step 2): its expected figures
 * (HouseholdPeople/expected.json) are what HouseholdPeople/expectations.php
 * works out from people.json and the household's earlier fixtures, so a change
 * to the data cannot leave them stale. The figures worked out by hand
 * (HouseholdPeople/WORKED.md) guard the script itself: each is written out
 * here as a number, not read from the script. No Keep code is used; roles and
 * Whose do not exist yet. Decisions H2 to H8 are approved; the people's names
 * and the investment accounts' owners are proposals.
 */
class HouseholdPeopleExpectationsTest extends TestCase
{
    private static function expected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdPeople/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/HouseholdPeople/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/HouseholdPeople/expected.json')), $json);
    }

    public function test_the_scripts_own_cross_checks_pass(): void
    {
        // Every Everyone figure equals the earlier fixtures' (0.2's balances and actuals, 0.3's reports,
        // 0.4's balances, 0.5's net worth and investment money, 0.6's paycheck deductions), each net worth
        // change adds up, and Shared + each person = Everyone in every figure of every section.
        $checks = self::expected()['checks'];

        $this->assertSame(271, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_people_and_their_roles(): void
    {
        $this->assertSame([
            ['dana', 'Dana Moreno', 'owner', true],
            ['luis', 'Luis Moreno', 'member', true],
            ['sam', 'Sam Moreno', 'viewer', true],
            ['elena', 'Elena Moreno', 'viewer', false],
        ], array_map(static fn (array $p): array => array_values($p), self::expected()['people']));
    }

    public function test_every_account_has_a_whose(): void
    {
        $whose = array_column(self::expected()['whose'], 'whose', 'name');

        // The plan's section G for the household's accounts, and this step's proposal for the investment accounts.
        $this->assertSame([
            'Everyday Checking' => null,
            'Joint Savings' => null,
            'Emergency Fund' => null,
            'Travel Rewards Visa' => null,
            'Everyday Cash Mastercard' => 'dana',
            'Wallet cash' => 'luis',
            'Car loan' => null,
            'Health savings (HSA)' => 'dana',
            'College checking' => null,
            'Fuel Rewards card' => null,
            'Loan from Aunt Rosa' => 'luis',
            'Oakline Home store card' => null,
            'Harborview Brokerage' => null,
            'Retirement IRA' => 'dana',
            'Coin exchange' => 'luis',
            'Hardware wallet' => 'sam',
        ], $whose);
    }

    public function test_accounts_today_by_hand(): void
    {
        $by = self::expected()['accounts_today']['by_whose'];

        // 4,218.36 + 12,650.00 + 8,005.12 - 1,284.57 - 14,872.19 - 860.00; 3,412.88 - 318.40; 142.00 - 1,200.00.
        $this->assertSame([989320, 785672, 309448, -105800, 0, 0], array_column($by, 'total'));
        $this->assertSame(785672 + 309448 - 105800, $by['everyone']['total']);
        // Twelve accounts, the two archived ones included at $0.00.
        $this->assertSame([12, 8, 2, 2, 0, 0], array_column($by, 'accounts'));
    }

    public function test_home_by_hand(): void
    {
        $home = self::expected()['home']['by_whose'];
        $figures = static fn (string $w): array => [$home[$w]['cash'], $home[$w]['credit_cards'], $home[$w]['cards_owed'], $home[$w]['spent_all_october'], $home[$w]['spent_in_budgeted_october']];

        $this->assertSame([2501548, -246297, 3, 515223, 507598], $figures('everyone'));
        $this->assertSame([2487348, -214457, 2, 506159, 499084], $figures('shared'));
        // The Mastercard's five October rows: 22.10 + 14.30 + 8.49 + 16.25 + 5.50 (no category).
        $this->assertSame([0, -31840, 1, 6664, 6114], $figures('dana'));
        // The farmers market, from Wallet cash.
        $this->assertSame([14200, 0, 0, 2400, 2400], $figures('luis'));
        $this->assertSame([0, 0, 0, 0, 0], $figures('sam'));
        $this->assertSame([0, 0, 0, 0, 0], $figures('elena'));
    }

    public function test_september_by_hand(): void
    {
        $months = self::expected()['months']['by_whose'];
        $worth = self::expected()['net_worth']['by_whose'];
        $sep = static fn (string $w): array => [$months[$w]['2026-09']['in'], $months[$w]['2026-09']['out'], $months[$w]['2026-09']['transfers_in'], $months[$w]['2026-09']['transfers_out'], $worth[$w]['2026-09']['change']];

        // [money in, money out, transfers in, transfers out, net worth's change]
        $this->assertSame([639056, 401276, 523197, 523197, 237780], $sep('everyone'));
        $this->assertSame([639056, 359100, 498947, 523197, 255706], $sep('shared'));
        // Thirteen Mastercard rows; the payment from checking of September 15.
        $this->assertSame([0, 25176, 14250, 0, -10926], $sep('dana'));
        // Six Wallet cash rows; the ATM withdrawal of September 12.
        $this->assertSame([0, 17000, 10000, 0, -7000], $sep('luis'));
    }

    public function test_a_debt_opened_in_october_moves_net_worth_without_money_out(): void
    {
        $luis = self::expected()['net_worth']['by_whose']['luis']['2026-10'];

        // 0 - 24.00 + 100.00 - 1,200.00 (Loan from Aunt Rosa, opened October 1).
        $this->assertSame(['2026-10-24', -105800, -112400, -120000], [$luis['day'], $luis['net_worth'], $luis['change'], $luis['opened']]);
    }

    public function test_the_year_by_hand(): void
    {
        $months = self::expected()['months']['by_whose'];
        $total = static fn (string $w, string $side): int => array_sum(array_column($months[$w], $side));

        $this->assertSame([8081523, 8081523, 0, 0, 0, 0], array_map(static fn (string $w): int => $total($w, 'in'), ['everyone', 'shared', 'dana', 'luis', 'sam', 'elena']));
        $this->assertSame([6863226, 6475142, 263484, 124600, 0, 0], array_map(static fn (string $w): int => $total($w, 'out'), ['everyone', 'shared', 'dana', 'luis', 'sam', 'elena']));
        $this->assertSame(6863226, 6475142 + 263484 + 124600);
    }

    public function test_with_the_investments_by_hand(): void
    {
        $oct = array_map(static fn (array $days): array => $days['2026-10-31'], self::expected()['investments']['value']['by_whose']);

        $this->assertSame([5698845, 2626573, 824750, 1372417, 875105, 0], array_column($oct, 'investment_accounts'));
        // The HSA's MWIDX: $1,412.88 cash + $2,004.05 holdings against $3,412.88 in the ledger.
        $this->assertSame(405, $oct['dana']['hsa_difference']);
        $this->assertSame([6688570, 3412245, 1134603, 1266617, 875105, 0], array_column($oct, 'net_worth'));
        $this->assertSame(6688570, 3412245 + 1134603 + 1266617 + 875105);
    }

    public function test_every_written_out_sum_adds_up(): void
    {
        $sums = self::expected()['sums'];

        $this->assertCount(43, $sums);
        $this->assertSame([], array_values(array_filter($sums, static fn (array $s): bool => $s['parts_add_up'] !== true)));
        foreach ($sums as $s) {
            $this->assertSame($s['everyone'], $s['shared'] + $s['dana'] + $s['luis'] + $s['sam'] + $s['elena'], $s['figure']);
        }
    }
}
