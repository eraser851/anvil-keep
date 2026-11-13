<?php

namespace Tests\Feature\Imports;

use App\Imports\PendingImports;
use App\Models\Import;
use App\Models\Transaction;
use DOMElement;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Faster categorizing in the import review (Keep 0.3, plan decision W11;
 * mockup import-review, WM16; mockup import-done): a category picker on
 * each new row, starting at "Needs a category" unless something set one;
 * "N need a category" as a count, with "Show only those" (a plain link, no
 * script); the chosen categories saved as yours when the file is imported;
 * and "Undo this import" in the notice that says it was imported.
 */
class ReviewCategoryPickerTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    private function pending(): array
    {
        $account = $this->account();
        $groceries = $this->starter('Food › Groceries');
        $request = $this->ofx($account, [
            ['2026-03-02', '-12.50', 'CORNER CAFE', 'B1'],
            ['2026-03-03', '-40.10', 'GREEN GROCER', 'B2'],
            ['2026-03-04', '-7.00', 'NEWS STAND', 'B3'],
        ]);
        $token = app(PendingImports::class)->put('statement.ofx', $request->bytes, $account->id, 1);

        return [$token, $groceries];
    }

    public function test_each_new_row_has_a_picker_and_what_needs_a_category_is_counted_with_a_filter(): void
    {
        [$token, $groceries] = $this->pending();

        $x = $this->xpath($this->htmlDocument($this->get(route('imports.pending.review', $token))->assertOk()->getContent()));
        $pickers = $x->query('//select[starts-with(@name, "category[")]');
        $this->assertSame(3, $pickers->length);
        foreach ($pickers as $picker) {
            /** @var DOMElement $picker */
            $this->assertSame('Needs a category', trim($x->query('./option[1]', $picker)->item(0)->textContent));
            $this->assertSame(1, $x->query('./option[@selected]', $picker)->length);
            $this->assertSame('', $x->query('./option[@selected]', $picker)->item(0)->getAttribute('value'));
            $label = $x->query('//label[@for="'.$picker->getAttribute('id').'"]');
            $this->assertSame(1, $label->length, 'each picker has its label');
        }
        $this->assertGreaterThan(0, $x->query('//select[@name="category[2]"]//option[@value="'.$groceries->id.'"]')->length);

        $count = $x->query('//*[contains(@class, "work-count")]')->item(0);
        $this->assertSame('3 need a category', trim($count->textContent));
        $only = $x->query('//a[normalize-space()="Show only those"]')->item(0);
        $this->assertSame(route('imports.pending.review', [$token, 'needs' => 1]), $only->getAttribute('href'));
    }

    public function test_show_only_those_lists_the_rows_that_need_a_category(): void
    {
        [$token, $groceries] = $this->pending();

        // A category chosen in the review is kept when the review is shown again with the filter.
        $x = $this->xpath($this->htmlDocument($this->withSession(['_old_input' => ['category' => ['2' => (string) $groceries->id]]])
            ->get(route('imports.pending.review', [$token, 'needs' => 1]))->assertOk()->getContent()));
        $this->assertSame(3, $x->query('//select[starts-with(@name, "category[")]')->length);
        $this->assertSame((string) $groceries->id, $x->query('//select[@name="category[2]"]//option[@selected]')->item(0)->getAttribute('value'));
        $this->assertSame(1, $x->query('//a[normalize-space()="Show every row"]')->length);
    }

    public function test_the_chosen_categories_are_saved_as_yours_and_the_notice_offers_undo(): void
    {
        [$token, $groceries] = $this->pending();

        $response = $this->post(route('imports.pending.commit', $token), ['category' => ['2' => (string) $groceries->id, '1' => '', '3' => '']]);
        $import = Import::query()->sole();
        $response->assertRedirect(route('imports.show', $import));

        $grocer = Transaction::query()->where('bank_text', 'GREEN GROCER')->sole();
        $this->assertSame($groceries->id, $grocer->category_id);
        $this->assertSame(Transaction::BY_YOU, $grocer->category_source);
        $this->assertNull(Transaction::query()->where('bank_text', 'CORNER CAFE')->sole()->category_id);

        $x = $this->xpath($this->htmlDocument($this->followRedirects($response)->assertOk()->getContent()));
        $link = $x->query('//*[contains(@class, "notice") and contains(@class, "success")]//a[normalize-space()="Undo this import"]')->item(0);
        $this->assertNotNull($link);
        $this->assertSame(route('imports.undo', $import), $link->getAttribute('href'));
    }

    public function test_a_category_that_cant_be_chosen_is_refused_without_importing(): void
    {
        [$token] = $this->pending();

        $this->post(route('imports.pending.commit', $token), ['category' => ['2' => '999999']])
            ->assertRedirect(route('imports.pending.review', $token))
            ->assertSessionHasErrors('form');
        $this->assertSame(0, Transaction::query()->count());
    }
}
