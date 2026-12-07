<?php

namespace Tests\Feature\Plan;

use App\Accounts\AccountKind;
use App\Categories\CategoryService;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Money\Money;
use App\Plan\Debt\InterestAndFees;
use App\Plan\Debt\StatementBalance;
use App\Plan\Debt\TermsText;
use App\Support\KeepException;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\TestCase;

/**
 * Keep 0.4, step 9: the "Interest and fees" category (a starter category
 * since 0.4, offered to an install made before it where the statement-balance
 * helper needs it: added to Bills, or brought back when retired, never made
 * twice); the helper's refusals; and the percentages typed into the terms.
 */
class DebtEdgeCasesTest extends TestCase
{
    use BuildsThePlan;
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_interest_and_fees_is_a_starter_and_is_offered_to_an_older_install(): void
    {
        $this->at('2026-12-01 09:00');
        $loan = $this->account('Car loan', AccountKind::Loan, '-1000.00', '2026-01-01');
        app(CategoryService::class)->installStarterSet();
        $found = app(InterestAndFees::class)->find();
        $this->assertSame('Bills › Interest and fees', $found?->label(), 'a starter category since 0.4');

        // An install made before 0.4 has no such category: the helper adds it to Bills.
        Category::query()->whereKey($found->id)->delete();
        $this->assertNull(app(InterestAndFees::class)->find());
        $added = app(StatementBalance::class)->add($loan, Money::of('1004.17'), '2026-11-30');
        $this->assertSame([-417, 'Bills › Interest and fees'], [$added->amount_minor, $added->category->label()]);
        $this->assertSame(1, Category::query()->where('name', 'Interest and fees')->count());

        // A retired one is brought back, not made twice.
        app(CategoryService::class)->retire($added->category);
        app(StatementBalance::class)->add($loan, Money::of('1010.00'), '2026-11-30');
        $this->assertSame(1, Category::query()->where('name', 'Interest and fees')->count());
        $this->assertNull(Category::query()->where('name', 'Interest and fees')->value('retired_at'));

        // With no Bills group at all, Bills is added with it.
        Category::query()->where('name', 'Interest and fees')->update(['name' => 'Something else']);
        CategoryGroup::query()->where('name', 'Bills')->update(['name' => 'Household bills']);
        $this->assertSame('Bills › Interest and fees', app(InterestAndFees::class)->ensure()->label());
    }

    public function test_the_statement_balance_refuses_what_it_cannot_do(): void
    {
        $this->at('2026-12-01 09:00');
        $loan = $this->account('Car loan', AccountKind::Loan, '-1000.00', '2026-01-01');
        $checking = $this->account('Checking', AccountKind::Checking, '100.00', '2026-01-01');
        $helper = app(StatementBalance::class);

        foreach ([
            [$checking, '100.00', '2026-11-30', 'The statement\'s balance is for a loan or a credit card.'],
            [$loan, '1000.00', '2026-11-30', 'Keep\'s balance on November 30, 2026 is already the statement\'s, −$1,000.00. There is nothing to add.'],
            [$loan, '1010.00', '2026-12-02', 'Choose the statement\'s date: today or a day before it.'],
        ] as [$account, $owed, $date, $why]) {
            try {
                $helper->add($account, Money::of($owed), $date);
                $this->fail("Expected a refusal: {$why}");
            } catch (KeepException $e) {
                $this->assertSame($why, $e->getMessage());
            }
        }

        $this->get(route('accounts.statement', $checking))->assertNotFound();
        $this->get(route('plan.debt.terms', $checking))->assertNotFound();
    }

    public function test_percentages_are_read_to_three_decimals(): void
    {
        $this->assertSame([22990, 2000, 0, 999999, 500, 1234], array_map(static fn (string $t): ?int => TermsText::parsePercent($t, 999999), ['22.99', '2', '0', '999.999', '.5', '1.234%']));
        $this->assertSame([null, null, null, null], array_map(static fn (string $t): ?int => TermsText::parsePercent($t, 100000), ['22.9999', '-1', 'abc', '100.001']));
        $this->assertSame(['22.99%', '2%', '0%', '6.49%', '0.5%'], array_map(TermsText::percent(...), [22990, 2000, 0, 6490, 500]));
        $this->assertSame(['the 1st', 'the 2nd', 'the 3rd', 'the 11th', 'the 21st', 'the 22nd', 'the 31st'], array_map(TermsText::due(...), [1, 2, 3, 11, 21, 22, 31]));
    }
}
