<?php

namespace Tests\Feature\Screens;

use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Archiving an account and retiring a category, in the words of the Keep 0.3
 * mockups (account-archive, WM25; category-retire, WM26): the history stays
 * in every past month; an account with money on it is archived once settled
 * (its balance at zero, or the day it closed); a used category can't be
 * deleted, so it is retired instead.
 */
class ArchiveAndRetireScreensTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_archiving_says_the_history_stays_and_offers_the_two_ways_to_settle(): void
    {
        $account = $this->account('Juniper card', opening: '0', on: '2026-01-31');
        $this->typed($account, '2026-02-02', '-318.40', 'Hardware store');

        $x = $this->xpath($this->htmlDocument($this->get(route('accounts.edit', $account))->assertOk()->getContent()));
        $panel = $x->query('//section[@aria-labelledby="archive-title"]')->item(0);
        $this->assertNotNull($panel);
        $text = preg_replace('/\s+/', ' ', $panel->textContent);
        $this->assertStringContainsString("Archiving hides it from the account pickers and lists. Its history stays in every past month: the budget, the reports and net worth don't change.", $text);
        $this->assertStringContainsString("Its balance today is \u{2212}\$318.40. An account is archived when it's settled:", $text);
        $this->assertStringContainsString('Wait until the balance is $0.00', $text);
        $this->assertStringContainsString('Or give the day it closed', $text);
        $this->assertSame(1, $x->query('.//input[@name="closed_on"]', $panel)->length);
    }

    public function test_a_used_category_says_it_cant_be_deleted_and_offers_to_retire_it(): void
    {
        $account = $this->account();
        $lessons = $this->starter('Kids › Lessons');
        $this->typed($account, '2026-02-02', '-120.00', 'Piano studio', $lessons);

        $this->get(route('categories.index'))->assertOk()
            ->assertSee("Lessons has 1 transaction, so it can't be deleted: that would change the months it is in.", false)
            ->assertSee("Retire it instead. It stays in every past month, in the reports and in the budget's history", false);
    }
}
