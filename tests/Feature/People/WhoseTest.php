<?php

namespace Tests\Feature\People;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Balances\CategoryTotal;
use App\Budget\BudgetService;
use App\History\Action;
use App\Models\Account;
use App\Models\HistoryEntry;
use App\Models\User;
use App\Money\Money;
use App\People\People;
use App\People\Whose;
use App\People\WhoseList;
use App\Reports\Reports;
use Tests\Concerns\PlaysAnotherSave;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheInvestments;
use Tests\Support\HouseholdRoles;
use Tests\Support\PermissionsMatrix;
use Tests\TestCase;

/**
 * Whose each account is, and what a Whose choice counts (Keep 0.7, plan
 * section B, H6; "Done when › Whose"): every choice's figures on Accounts,
 * Home, Spending and Reports are HouseholdPeople/expected.json's, worked out
 * without Keep's code, to the cent, and Shared and each person add up to
 * Everyone in Keep's own figures.
 */
class WhoseTest extends TestCase
{
    use BuildsTheInvestments;
    use PlaysAnotherSave;
    use RunsOnEngines;

    /** @var array<string, User> */
    private array $users = [];

    public function test_every_choices_figures_are_the_fixtures_to_the_cent(): void
    {
        $this->buildThePlan();
        $this->giveTheAccounts($this->accounts);
        $this->at('2026-10-24 18:00');
        $expected = $this->expected();
        $balances = app(Balances::class);
        $reports = app(Reports::class);
        $got = [];

        foreach ($this->choices() as $key => $whose) {
            // Accounts: the open ones by kind (the archived two are at $0.00), and whose they are.
            $accounts = $expected['accounts_today']['by_whose'][$key];
            $today = Money::sum(array_map(static fn ($g): Money => $g->total, $balances->byKind('2026-10-24', $whose)))->minor();
            $this->assertSame($accounts['total'], $today, "Accounts, {$key}");
            $this->assertSame($accounts['accounts'], $whose->accounts(Account::query())->count(), "accounts of {$key}");

            // Home.
            $want = $expected['home']['by_whose'][$key];
            $home = $balances->home('2026-10-24', $whose);
            $spent = Money::sum(app(BudgetService::class)->spentBy('2026-10', $whose))->minor();
            $this->assertSame(
                [$want['cash'], $want['credit_cards'], $want['cards_owed'], $want['net_worth'], $accounts['own'], $accounts['owe'], $want['spent_in_budgeted_october']],
                [$home->cash->minor(), $home->credit->minor(), $home->cardsOwed, $home->net->minor(), $home->own->minor(), $home->owe->minor(), $spent],
                "Home, {$key}",
            );
            $six = array_map(self::cents(...), $reports->inOut('2026-05', '2026-10', $whose)->rows);
            $this->assertSame($want['six_months'], $six, "Home's six months, {$key}");
            $got[$key] = [$today, $home->cash->minor(), $home->credit->minor(), $home->cardsOwed, $home->needCategory, $spent];

            // Spending, every month, and Reports over the same twelve.
            $inOut = $reports->inOut('2025-11', '2026-10', $whose)->rows;
            $spending = $reports->spending('2025-11', '2026-10', $whose);
            $worth = $reports->netWorth('2025-11', '2026-10', $whose)->rows;

            foreach ($expected['months']['by_whose'][$key] as $month => $m) {
                $view = $balances->spendingMonth((int) substr($month, 0, 4), (int) substr($month, 5, 2), null, $whose);
                $this->assertSame([$m['in'], $m['out']], [$view->totalIn->minor(), $view->totalOut->minor()], "Spending, {$key}, {$month}");
                $this->assertSame(self::wanted($m['out_by_category'], $m['needs_category_out']), self::totals($view->out), "money out by category, {$key}, {$month}");
                $this->assertSame(self::wanted($m['in_by_category'], $m['needs_category_in']), self::totals($view->in), "money in by category, {$key}, {$month}");
                $this->assertSame(['in' => $m['in'], 'out' => $m['out'], 'net' => $m['net']], self::cents($inOut[$month]), "In and out, {$key}, {$month}");
                $this->assertSame([$m['out'], $m['needs_category_out']], [$spending->totals[$month]->minor(), $spending->needs[$month]->minor()], "Spending by category, {$key}, {$month}");

                $w = $expected['net_worth']['by_whose'][$key][$month];
                $groups = array_map(static fn (Money $a): int => $a->minor(), $worth[$month]['groups']);
                $this->assertSame([$w['day'], $w['net_worth'], $w['change'], $w['groups']], [$worth[$month]['day'], $worth[$month]['net']->minor(), $worth[$month]['change']->minor(), $groups], "Net worth, {$key}, {$month}");
                array_push($got[$key], $view->totalIn->minor(), $view->totalOut->minor(), $worth[$month]['net']->minor(), $worth[$month]['change']->minor(), ...array_values($groups));
            }
        }

        $this->assertAddsUp($got);
    }

    public function test_with_the_investment_accounts(): void
    {
        $this->withInvestments('2026-12-14 12:00');
        $keyed = [];
        foreach ([...array_map(static fn (Account $a): int => $a->id, $this->accounts), ...$this->investAccounts] as $key => $id) {
            $keyed[$key] = Account::query()->findOrFail($id);
        }
        $this->giveTheAccounts($keyed);
        $expected = $this->expected()['investments'];
        $months = $this->expected()['months']['by_whose'];
        $got = [];

        foreach ($this->choices() as $key => $whose) {
            $worth = app(Reports::class)->netWorth('2025-11', '2026-10', $whose)->rows;
            $inOut = app(Reports::class)->inOut('2025-11', '2026-10', $whose)->rows;
            $got[$key] = [];

            foreach ($expected['value']['by_whose'][$key] as $day => $want) {
                $this->assertSame($want['net_worth'], $worth[substr($day, 0, 7)]['net']->minor(), "Net worth, {$key}, {$day}");
                $got[$key][] = $worth[substr($day, 0, 7)]['net']->minor();
            }

            // The dividends, fees and interest land in the account they are in. October here runs to its last day.
            foreach ($expected['money']['by_whose'][$key] as $month => $more) {
                $this->assertSame([$months[$key][$month]['in'] + $more['in'], $months[$key][$month]['out'] + $more['out']], [$inOut[$month]['in']->minor(), $inOut[$month]['out']->minor()], "In and out, {$key}, {$month}");
            }

            $home = app(Balances::class)->home('2026-10-31', $whose);
            $this->assertSame($expected['value']['by_whose'][$key]['2026-10-31']['net_worth'], $home->net->minor(), "Home, {$key}");
            $got[$key][] = $home->investments->minor();
        }

        $this->assertAddsUp($got);
    }

    public function test_giving_an_account_to_someone(): void
    {
        $this->users = HouseholdRoles::make();
        $this->actingAs($this->users['dana']);
        $service = app(AccountService::class);
        $account = $service->add('Test card', AccountKind::Credit, Money::zero(), '2026-09-30', ownerUserId: $this->users['luis']->id);
        $this->assertSame('Luis Moreno', $account->owner->name);

        $service->update($account, ['name' => 'Test card two']);
        $this->assertSame($this->users['luis']->id, $account->refresh()->owner_user_id, 'Not named, not changed.');

        $service->update($account, ['owner_user_id' => $this->users['dana']->id]);
        $service->update($account, ['owner_user_id' => null]);
        $this->assertNull($account->refresh()->owner_user_id);
        $entry = HistoryEntry::query()->where('action', Action::ACCOUNT_EDITED)->orderByDesc('id')->firstOrFail();
        $this->assertSame([['owner_user_id' => $this->users['dana']->id], ['owner_user_id' => null]], [$entry->old_values, $entry->new_values]);

        foreach ([$this->users['elena']->id, 999999] as $nobody) {
            $this->assertRefused('Choose Shared or one of the household', fn () => $service->update($account, ['owner_user_id' => $nobody]));
            $this->assertRefused('Choose Shared or one of the household', fn () => $service->add('Another', AccountKind::Cash, Money::zero(), '2026-09-30', ownerUserId: $nobody));
        }
    }

    public function test_someone_turned_off_is_a_choice_only_while_an_account_is_theirs(): void
    {
        $this->users = HouseholdRoles::make();
        $this->actingAs($this->users['dana']);
        $list = app(WhoseList::class);
        $keys = fn (array $choices): array => array_map(static fn (Whose $w): string => $w->label, $choices);

        $this->assertSame(['Everyone', 'Shared', 'Dana Moreno', 'Luis Moreno', 'Sam Moreno'], $keys($list->all()));
        $this->assertTrue($list->offered());

        $account = app(AccountService::class)->add('Test cash', AccountKind::Cash, Money::of('10.00'), '2026-09-30', ownerUserId: $this->users['sam']->id);
        app(People::class)->turnOff(HouseholdRoles::person($this->users['sam']));

        $this->assertSame(['Everyone', 'Shared', 'Dana Moreno', 'Luis Moreno', 'Sam Moreno'], $keys($list->all()));
        $this->assertSame(['Shared', 'Dana Moreno', 'Luis Moreno', 'Sam Moreno'], $keys($list->forAccount($account)));
        $this->assertSame(['Shared', 'Dana Moreno', 'Luis Moreno'], $keys($list->forAccount()));
        // It is still theirs when something else about it changes.
        app(AccountService::class)->update($account, ['name' => 'Test cash tin', 'owner_user_id' => $this->users['sam']->id]);

        app(AccountService::class)->update($account, ['owner_user_id' => null]);
        $this->assertSame(['Everyone', 'Shared', 'Dana Moreno', 'Luis Moreno'], $keys($list->all()));

        $this->assertSame('Luis Moreno', $list->find((string) $this->users['luis']->id)->label);
        foreach ([null, '', 'nonsense', '999999', (string) $this->users['sam']->id] as $other) {
            $this->assertTrue($list->find($other)->isEveryone());
        }
    }

    public function test_a_household_of_one_is_offered_no_choice(): void
    {
        User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => 'a long test password']);

        $this->assertFalse(app(WhoseList::class)->offered());
    }

    /** @param array<string, Account> $accounts by the fixture's keys */
    private function giveTheAccounts(array $accounts): void
    {
        $this->assertSame(0, User::query()->count(), 'The builders make no person of their own.');
        $this->users = HouseholdRoles::make();
        $whose = PermissionsMatrix::people()['whose'];

        foreach ([...$whose['accounts'], ...$whose['investment_accounts']] as $key => $person) {
            if ($person !== null && isset($accounts[$key])) {
                app(AccountService::class)->update($accounts[$key], ['owner_user_id' => $this->users[$person]->id]);
            }
        }
    }

    /** @return array<string, Whose> the six of expected.json, Elena's too, who is in no list */
    private function choices(): array
    {
        $choices = ['everyone' => Whose::everyone(), 'shared' => Whose::shared()];

        foreach ($this->users as $key => $user) {
            $choices[$key] = Whose::person($user->id, $user->name);
        }

        return $choices;
    }

    /** @return array<string, mixed> */
    private function expected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdPeople/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Keep's own figures, not the fixture's.
     *
     * @param  array<string, list<int>>  $got
     */
    private function assertAddsUp(array $got): void
    {
        foreach ($got['everyone'] as $i => $everyone) {
            $this->assertSame($everyone, array_sum(array_map(static fn (array $g): int => $g[$i], array_diff_key($got, ['everyone' => 0]))), "figure {$i}");
        }
    }

    /**
     * @param  array<string, Money>  $row
     * @return array<string, int>
     */
    private static function cents(array $row): array
    {
        return array_map(static fn (Money $m): int => $m->minor(), $row);
    }

    /**
     * @param  list<CategoryTotal>  $totals
     * @return array<string, int>
     */
    private static function totals(array $totals): array
    {
        $lines = [];

        foreach ($totals as $t) {
            $lines[$t->category === null ? '' : $t->category->label()] = $t->amount->minor();
        }

        ksort($lines);

        return $lines;
    }

    /**
     * @param  array<string, int>  $byCategory
     * @return array<string, int>
     */
    private static function wanted(array $byCategory, int $needs): array
    {
        $lines = $byCategory + ($needs === 0 ? [] : ['' => $needs]);
        ksort($lines);

        return $lines;
    }
}
