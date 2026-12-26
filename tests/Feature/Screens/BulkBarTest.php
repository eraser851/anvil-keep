<?php

namespace Tests\Feature\Screens;

use App\Models\HistoryEntry;
use App\Models\Transaction;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The transaction list's bulk bar (Keep 0.3, plan item F; mockup
 * transactions-bulk, WM24): a category, a payee and a memo set together on
 * the ticked transactions; an empty field changes nothing; the count reads
 * "3 ticked" and is never "0 selected"; the category filter's "Needs a
 * category" says how many.
 */
class BulkBarTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_the_bar_has_a_category_a_payee_and_a_memo(): void
    {
        $account = $this->account();
        $this->typed($account, '2026-03-02', '-4.50', 'BLUE BOTTLE');

        $x = $this->xpath($this->htmlDocument($this->get(route('spending'))->assertOk()->getContent()));
        $bar = $x->query('//form[contains(@class, "bulk-bar")]')->item(0);
        $this->assertNotNull($bar);
        $this->assertSame('Leave as it is', trim($x->query('.//select[@name="category"]/option[1]', $bar)->item(0)->textContent));
        foreach (['payee' => 'Payee', 'memo' => 'Memo'] as $name => $label) {
            $input = $x->query('.//input[@name="'.$name.'"]', $bar)->item(0);
            $this->assertNotNull($input, $name);
            $this->assertSame($label, trim($x->query('.//label[@for="'.$input->getAttribute('id').'"]', $bar)->item(0)->textContent));
        }

        // The category filter counts what needs a category.
        $this->assertSame('Needs a category (1)', trim($x->query('//select[@name="category"]/option[@value="none"]')->item(0)->textContent));

        $script = (string) file_get_contents(resource_path('js/keep.js'));
        $this->assertStringContainsString('${ticked} ticked', $script);
        $this->assertStringNotContainsString(' selected`', $script);
    }

    /** How it arrives and stays with no script; what the script makes of it is in tests/browser/behaviours.cjs. */
    public function test_the_bar_arrives_open_above_the_table_with_the_quiet_line_hidden(): void
    {
        $account = $this->account();
        $this->typed($account, '2026-03-02', '-4.50', 'BLUE BOTTLE');

        foreach ([route('spending') => 'bulk', route('accounts.show', $account) => null] as $page => $id) {
            $x = $this->xpath($this->htmlDocument($this->get($page)->assertOk()->getContent()));
            $table = $x->query('//table[@data-bulk-table]');
            $this->assertSame(1, $table->length, $page);
            $form = $table->item(0)->getAttribute('data-bulk-table');
            $this->assertNotSame('', $form);

            // Open, before the table, named, and each row's box belongs to it.
            $bar = $x->query('//form[@id="'.$form.'"][contains(@class, "bulk-bar")][@aria-label="Sort the ticked transactions"][not(@hidden)][following::table[@data-bulk-table="'.$form.'"]]');
            $this->assertSame(1, $bar->length, $page);
            $this->assertSame(1, $x->query('//table[@data-bulk-table]/tbody//input[@type="checkbox"][@form="'.$form.'"]')->length, $page);
            $this->assertSame(1, $x->query('.//a[@data-bulk-clear][@href][normalize-space()="Clear selection"]', $bar->item(0))->length);

            // The script's quiet line starts hidden; one polite live region, outside the bar, empty until something is ticked.
            $hint = $x->query('//p[@data-bulk-hint="'.$form.'"]')->item(0);
            $this->assertTrue($hint->hasAttribute('hidden'));
            $this->assertSame('Tick transactions to sort them', trim($hint->textContent));
            $said = $x->query('//*[@data-bulk-said="'.$form.'"][@role="status"][not(ancestor::form)]');
            $this->assertSame(1, $said->length, $page);
            $this->assertSame('', trim($said->item(0)->textContent));
        }
    }

    public function test_an_empty_field_changes_nothing_and_the_others_are_set_together(): void
    {
        $account = $this->account();
        $groceries = $this->starter('Food › Groceries');
        $dining = $this->starter('Food › Dining out');
        $a = $this->typed($account, '2026-03-02', '-4.50', 'BLUE BOTTLE', $groceries, 'Morning');
        $b = $this->typed($account, '2026-03-03', '-5.25', 'SIGHTGLASS');
        $c = $this->typed($account, '2026-03-04', '-9.99', 'NEWS STAND');

        // The payee only: the category and the memo stay as they are.
        $this->post(route('spending.categorize'), ['picked' => [$a->id, $b->id], 'category' => '', 'payee' => 'Coffee out', 'memo' => ''])
            ->assertRedirect(route('spending'))
            ->assertSessionHas('status', 'Set the payee on 2 transactions.');
        $this->assertSame(['Coffee out', 'Coffee out', 'NEWS STAND'], [$a->refresh()->payee, $b->refresh()->payee, $c->refresh()->payee]);
        $this->assertSame([$groceries->id, null], [$a->category_id, $b->category_id]);
        $this->assertSame(['Morning', null], [$a->memo, $b->memo]);
        $this->assertSame(Transaction::BY_YOU, $a->payee_source);

        // A category and a memo together, in one batch of the history.
        $before = HistoryEntry::query()->count();
        $this->post(route('spending.categorize'), ['picked' => [$a->id, $b->id], 'category' => (string) $dining->id, 'payee' => '', 'memo' => 'Coffee with friends'])
            ->assertSessionHas('status', 'Set Food › Dining out and the memo on 2 transactions.');
        $this->assertSame([$dining->id, $dining->id], [$a->refresh()->category_id, $b->refresh()->category_id]);
        $this->assertSame(['Coffee with friends', 'Coffee with friends'], [$a->memo, $b->memo]);
        $this->assertSame(['Coffee out', 'Coffee out'], [$a->payee, $b->payee]);
        $this->assertGreaterThan($before, HistoryEntry::query()->count());
    }

    public function test_nothing_chosen_asks_for_something(): void
    {
        $account = $this->account();
        $a = $this->typed($account, '2026-03-02', '-4.50', 'BLUE BOTTLE');

        $this->post(route('spending.categorize'), ['picked' => [$a->id], 'category' => '', 'payee' => '  ', 'memo' => ''])
            ->assertRedirect(route('spending'))
            ->assertSessionHasErrors(['picked' => 'Choose a category or a tag, or type a payee or a memo, to set on the ticked ones.']);
        $this->assertSame('BLUE BOTTLE', $a->refresh()->payee);
    }
}
