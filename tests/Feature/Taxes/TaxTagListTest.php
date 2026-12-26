<?php

namespace Tests\Feature\Taxes;

use App\Models\HistoryEntry;
use App\Models\TaxTag;
use App\Taxes\StarterTags;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Taxes › Tags and Taxes › Year (Keep 0.6, plan sections A and J; Z3): the
 * starter list offered once with none ticked, "Make your own", a name used
 * twice refused, renaming, the order, retiring a used tag (never deleting it)
 * and deleting one never used; Year's first-use, empty and filled states.
 */
class TaxTagListTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_the_starter_list_is_offered_once_with_none_ticked(): void
    {
        $this->assertCount(15, StarterTags::all());
        $this->assertSame(['Medical and dental', 'Charitable giving', 'Childcare', 'Education', 'Health savings account contributions', 'Retirement contributions', 'State and local taxes paid', 'Property tax', 'Mortgage interest', 'Home office', 'Work expenses not reimbursed', 'Withholding: federal', 'Withholding: state', 'Estimated payment: federal', 'Estimated payment: state'], array_keys(StarterTags::all()));

        foreach ([route('taxes'), route('taxes.tags')] as $page) {
            $x = $this->xpath($this->htmlDocument($this->get($page)->assertOk()->assertSee('Offered once')->assertSee("Keep doesn't know whether any of them applies to you.", false)->getContent()));
            $boxes = $x->query('//input[@name="starters[]"]');
            $this->assertSame(15, $boxes->length);
            foreach ($boxes as $box) {
                $this->assertFalse($box->hasAttribute('checked'), 'No starter tag is ticked for the person.');
            }
            $this->assertSame('Tags to add (none is ticked for you)', trim($x->query('//fieldset/legend')->item(0)->textContent));
        }

        // Nothing ticked asks for a tick; "Not now" ends the offer.
        $this->post(route('taxes.tags.starters'), [])->assertSessionHasErrors('starters');
        $this->post(route('taxes.tags.not-now'))->assertRedirect(route('taxes.tags'));
        $this->get(route('taxes.tags'))->assertSee('No tags yet')->assertDontSee('Offered once')->assertSee('Choose tags to start with');
        $this->get(route('taxes'))->assertDontSee('Offered once')->assertSee('Nothing for '.now()->format('Y').' yet');

        // Two ticked: added in the list's order, purposes as the list has them.
        $this->post(route('taxes.tags.starters'), ['starters' => ['Withholding: federal', 'Medical and dental']])->assertSessionHas('status', 'Added 2 tags.');
        $this->assertSame([['Medical and dental', 'medical', 1], ['Withholding: federal', 'withholding', 2]], TaxTag::query()->orderBy('position')->get()->map(fn (TaxTag $t): array => [$t->name, $t->purpose->value, $t->position])->all());
    }

    public function test_make_your_own_refuses_a_name_already_used_and_keeps_the_rest(): void
    {
        $this->post(route('taxes.tags.store'), ['name' => 'Childcare', 'purpose' => 'other', 'note' => 'Ask Dana whether the summer camp counts'])->assertRedirect(route('taxes.tags'));
        $this->assertSame('Ask Dana whether the summer camp counts', TaxTag::query()->firstOrFail()->note);

        $this->from(route('taxes.tags'))->post(route('taxes.tags.store'), ['name' => ' childcare ', 'purpose' => 'medical'])
            ->assertRedirect(route('taxes.tags'))
            ->assertSessionHasErrors(['name' => 'There is already a tag named Childcare.']);
        $this->assertSame(1, TaxTag::query()->count());

        $x = $this->xpath($this->htmlDocument($this->get(route('taxes.tags'))->assertOk()->getContent()));
        $this->assertSame(['Medical', 'Charitable giving', 'Withholding', 'Estimated payment', 'Other'], array_map(static fn ($o): string => trim($o->textContent), iterator_to_array($x->query('//select[@name="purpose"]/option'))));
        $this->assertStringContainsString('Decides only where its total appears on the Year tab and in the package.', $x->document->saveHTML());
        $this->post(route('taxes.tags.store'), ['name' => '', 'purpose' => 'other'])->assertSessionHasErrors(['name' => 'Give the tag a name.']);
    }

    public function test_renaming_reordering_retiring_and_deleting(): void
    {
        $tags = app(TagService::class);
        $a = $tags->add('Medical and dental', TagPurpose::Medical);
        $b = $tags->add('Charitable giving', TagPurpose::Charitable);
        $c = $tags->add('Home office', TagPurpose::Other);

        $this->put(route('taxes.tags.update', $c), ['name' => 'Office at home', 'purpose' => 'other', 'note' => ''])->assertRedirect(route('taxes.tags'));
        $this->assertSame('Office at home', $c->refresh()->name);
        $this->put(route('taxes.tags.update', $c), ['name' => 'Charitable Giving', 'purpose' => 'other'])->assertSessionHasErrors(['name' => 'There is already a tag named Charitable giving.']);

        $this->post(route('taxes.tags.move', $c), ['direction' => 'up'])->assertRedirect(route('taxes.tags'));
        $this->assertSame(['Medical and dental', 'Office at home', 'Charitable giving'], $tags->all()->pluck('name')->all());

        // A tag on an item is retired, never deleted; one never used is deleted.
        $account = $this->account();
        $t = $this->typed($account, '2026-03-02', '-30.00', 'Kaiser');
        $tags->choose($t, [$a->id]);
        $x = $this->xpath($this->htmlDocument($this->get(route('taxes.tags'))->getContent()));
        $this->assertSame(1, $x->query('//form[@action="'.route('taxes.tags.retire', $a).'"]')->length);
        $this->assertSame(1, $x->query('//form[@action="'.route('taxes.tags.destroy', $b).'"]')->length);
        $this->delete(route('taxes.tags.destroy', $a))->assertSessionHasErrors('form');
        $this->assertNotNull($a->fresh());

        $this->post(route('taxes.tags.retire', $a))->assertRedirect(route('taxes.tags'));
        $this->assertTrue($a->refresh()->isRetired());
        $this->assertSame($a->id, $t->tagLinks()->value('tax_tag_id'), 'A retired tag stays on its items.');
        $this->assertNotContains($a->id, $tags->usable()->pluck('id')->all());
        $this->post(route('taxes.tags.restore', $a));
        $this->assertFalse($a->refresh()->isRetired());

        $this->delete(route('taxes.tags.destroy', $b))->assertRedirect(route('taxes.tags'));
        $this->assertNull($b->fresh());
        $this->assertSame(['tax_tag.added', 'tax_tag.retired', 'tax_tag.restored'], HistoryEntry::query()->where('subject_type', 'tax_tag')->where('subject_id', $a->id)->orderBy('id')->pluck('action')->all());
        $this->assertSame(1, HistoryEntry::query()->where('subject_type', 'tax_tag')->where('action', 'tax_tag.deleted')->count());
    }

    public function test_change_the_order_shows_up_and_down_in_place_of_edit_and_retire(): void
    {
        $tags = app(TagService::class);
        $a = $tags->add('Medical and dental', TagPurpose::Medical);
        $rows = function (array $query = []): array {
            $x = $this->xpath($this->htmlDocument($this->get(route('taxes.tags', $query))->assertOk()->getContent()));

            return array_map(static fn ($row): array => array_map(static fn ($n): string => trim(preg_replace('/\s+/', ' ', $n->textContent)), iterator_to_array($x->query('.//a | .//button', $row))), iterator_to_array($x->query('//td[contains(@class, "actions-cell")]')));
        };

        // One tag: nothing to put in order.
        $this->get(route('taxes.tags', ['order' => 1]))->assertDontSee('Change the order');
        $this->assertSame([['Edit Medical and dental', 'Delete Medical and dental']], $rows(['order' => 1]));

        $tags->add('Charitable giving', TagPurpose::Charitable);
        $c = $tags->add('Home office', TagPurpose::Other);
        $tags->choose($this->typed($this->account(), '2026-03-02', '-30.00', 'Kaiser'), [$a->id]);
        $this->get(route('taxes.tags', ['year' => 2025]))->assertSee('href="'.e(route('taxes.tags', ['year' => 2025, 'order' => 1])).'">Change the order</a>', false);
        $this->assertSame([['Edit Medical and dental', 'Retire Medical and dental'], ['Edit Charitable giving', 'Delete Charitable giving'], ['Edit Home office', 'Delete Home office']], $rows());

        $this->get(route('taxes.tags', ['year' => 2025, 'order' => 1]))->assertSee('href="'.route('taxes.tags', ['year' => 2025]).'">Done</a>', false)->assertDontSee('Change the order');
        $this->assertSame([['Down: move Medical and dental down'], ['Up: move Charitable giving up', 'Down: move Charitable giving down'], ['Up: move Home office up']], $rows(['order' => 1]));

        // A move goes back to the order view, in the year it was open on, and says where the tag stands.
        $this->post(route('taxes.tags.move', $c), ['direction' => 'up', 'order' => '1', 'year' => '2025'])->assertRedirect(route('taxes.tags', ['year' => 2025, 'order' => 1]))
            ->assertSessionHas('status', 'Moved Home office up.')->assertSessionHas('status_detail', 'It is now number 2 of 3.');
        $this->post(route('taxes.tags.move', $c), ['direction' => 'up', 'order' => '1'])->assertRedirect(route('taxes.tags', ['order' => 1]))
            ->assertSessionHas('status_detail', 'It is now number 1 of 3.');
        $this->assertSame(['Home office', 'Medical and dental', 'Charitable giving'], $tags->all()->pluck('name')->all());
    }

    public function test_the_year_shows_each_tags_total_by_the_sign_rule_with_a_refund_lowering_it(): void
    {
        $tags = app(TagService::class);
        $medical = $tags->add('Medical and dental', TagPurpose::Medical);
        $account = $this->account(on: '2025-11-30');
        $tags->choose($this->typed($account, '2026-03-02', '-30.00', 'Kaiser Permanente Copay'), [$medical->id]);
        $tags->choose($this->typed($account, '2026-04-02', '-18.99', 'CVS/Pharmacy'), [$medical->id]);
        $tags->choose($this->typed($account, '2026-04-09', '12.50', 'CVS/Pharmacy'), [$medical->id]);
        $tags->choose($this->typed($account, '2025-12-30', '-5.00', 'Walgreens'), [$medical->id]);

        $page = $this->get(route('taxes', ['year' => 2026]))->assertOk()
            ->assertSee('Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total.')
            ->assertSee('Tags by purpose');
        $x = $this->xpath($this->htmlDocument($page->getContent()));
        $row = $x->query('//table//tr[td[1][normalize-space()="Medical and dental"]]')->item(0);
        $this->assertNotNull($row);
        $this->assertSame(['Medical and dental', 'Medical', '3', '$36.49: the items tagged Medical and dental'], array_map(static fn ($td): string => trim(preg_replace('/\s+/', ' ', $td->textContent)), iterator_to_array($x->query('./td', $row))));
        $this->assertSame(['2026', '2025'], array_map(static fn ($o): string => trim($o->textContent), iterator_to_array($x->query('//select[@name="year"]/option'))));
        $this->get(route('taxes.tags', ['year' => 2025]))->assertSee('$5.00');
    }
}
