<?php

namespace Tests\Support;

use App\Categories\CategoryService;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Sample\SampleHousehold;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * The sample household (Keep 0.2, plan decision V11) loaded the way Home's
 * first run loads it, on October 24, 2026 at noon: the twelve-month fixture's
 * rows, budgets, rules and recurring items, in a second or two. For the 0.2
 * screens' tests; HouseholdYearPlansTest checks the same figures built through
 * the imports.
 */
trait LoadsTheSample
{
    protected function loadTheSample(string $now = '2026-10-24 12:00'): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($now, 'UTC'));
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));

        app(CategoryService::class)->installStarterSet();
        app(SampleHousehold::class)->load();
    }

    protected function sampleAccount(string $name): Account
    {
        return Account::query()->where('name', $name)->sole();
    }

    /** "Food › Groceries" as a category. */
    protected function sampleCategory(string $label): Category
    {
        [$group, $name] = explode(" \u{203A} ", $label);

        return Category::query()->whereHas('group', fn ($q) => $q->where('name', $group))->where('name', $name)->firstOrFail();
    }

    protected function sampleTransaction(string $date, string $payee): Transaction
    {
        return Transaction::query()->where('date', $date)->where('payee', $payee)->firstOrFail();
    }
}
