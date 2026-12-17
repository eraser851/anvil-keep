<?php

namespace Tests\Feature\Taxes;

use App\Accounts\AccountKind;
use App\History\Describe;
use App\History\History;
use App\Imports\PendingImports;
use App\Models\Rule;
use App\Models\TaxTag;
use App\Models\TaxTagDismissal;
use App\Models\TaxTagLink;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use App\Rules\RuleService;
use App\Rules\RuleText;
use App\Support\KeepException;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use App\Taxes\TagTotals;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Tags on items (Keep 0.6, plan section A; Z4 to Z6): the picker on a
 * transaction's page, its lines' pickers, splitting and unsplitting, the
 * bulk bar, Spending's filter and mark, a category's suggested tag (on save,
 * import and a new category; the past only through the preview), the rules'
 * "add a tag" (on import and "Apply to past"), "your own choices win",
 * transfers, deleting, and moving an item to another tax year with a reason.
 */
class TaggingTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    private TagService $tags;

    private TaxTag $medical;

    private TaxTag $giving;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tags = app(TagService::class);
        $this->medical = $this->tags->add('Medical and dental', TagPurpose::Medical);
        $this->giving = $this->tags->add('Charitable giving', TagPurpose::Charitable);
    }

    public function test_the_picker_on_a_transactions_page_tags_it_and_untagging_is_remembered(): void
    {
        $account = $this->account();
        $t = $this->typed($account, '2026-03-02', '-18.99', 'Walgreens', $this->starter('Health › Pharmacy'));

        $x = $this->xpath($this->htmlDocument($this->get(route('transactions.edit', $t))->assertOk()->assertSee('Any number of tags; each counts the whole amount.')->getContent()));
        $this->assertSame('Tax tags', trim($x->query('//fieldset[.//input[@name="tax_tags[]"]]/legend')->item(0)->textContent));
        $this->assertSame(2, $x->query('//input[@name="tax_tags[]"]')->length);

        $this->put(route('transactions.update', $t), $this->form($t) + ['tags_for' => 'whole', 'tax_tags' => [(string) $this->medical->id]])->assertRedirect(route('transactions.edit', $t));
        $link = TaxTagLink::query()->where('transaction_id', $t->id)->sole();
        $this->assertSame([$this->medical->id, TaxTagLink::BY_YOU], [$link->tax_tag_id, $link->set_by]);
        $this->get(route('transactions.edit', $t))->assertSee('Counts in 2026, the year of its date. Keep never moves an item by itself.')->assertSee('Medical and dental: you');

        // Unticked: taken off, and remembered.
        $this->put(route('transactions.update', $t), $this->form($t) + ['tags_for' => 'whole', 'tax_year' => '2026'])->assertRedirect(route('transactions.edit', $t));
        $this->assertSame(0, TaxTagLink::query()->count());
        $this->assertSame(1, TaxTagDismissal::query()->where('transaction_id', $t->id)->count());
        $texts = array_map(static fn (array $e): string => strip_tags((string) $e['text']), Describe::entries(History::of('transaction', $t->id)));
        $this->assertContains('Tagged Medical and dental by you.', $texts);
        $this->assertContains('Tag Medical and dental removed by you: no rule or category adds it again.', $texts);

        // A transfer shows no picker and takes no tag.
        $savings = $this->account('Savings', AccountKind::Savings);
        app(TransferService::class)->markWithNewSide($t, $savings);
        $this->get(route('transactions.edit', $t))->assertDontSee('name="tax_tags[]"', false);
    }

    public function test_a_rule_adds_its_tag_on_import_and_to_the_past_but_never_where_you_removed_it(): void
    {
        $account = $this->account();
        $old = $this->imports()->commit($this->ofx($account, [['2026-02-03', '-12.00', 'WALGREENS #3321', 'A1'], ['2026-02-10', '-15.99', 'WALGREENS #3321', 'A2']], 'feb.ofx'));
        $this->assertSame(2, $old->added_count);
        $rows = Transaction::query()->orderBy('date')->get();
        $this->tags->choose($rows[0], [$this->giving->id]);
        $this->tags->choose($rows[0], []); // took Charitable giving off by hand: no effect on the rule's tag

        $rule = app(RuleService::class)->add(['name' => 'Walgreens is medical', 'match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'WALGREENS', 'tax_tag_id' => $this->medical->id]);
        $this->assertSame('When the bank\'s text contains <q>WALGREENS</q>: add the tag <strong>Medical and dental</strong>.', (string) RuleText::sentence($rule->load('tag')));

        // The past only through "Apply to past", after its preview.
        $this->assertSame(0, TaxTagLink::query()->count());
        $this->get(route('rules.apply'))->assertSee('2 tax tags would be added');
        $this->assertCount(2, $this->tags->rulePast($rule));
        $this->assertSame(2, app(RuleService::class)->applyToPast($rule)['tags']);

        // The person takes the rule's tag off the birthday cards: remembered against the rule, and never added again.
        $this->tags->choose($rows[1], []);
        $this->assertSame($rule->id, TaxTagDismissal::query()->where('transaction_id', $rows[1]->id)->value('rule_id'));
        $this->assertCount(0, $this->tags->rulePast($rule));
        $this->assertSame([[$rows[0]->id, TaxTagLink::BY_RULE, $rule->id]], TaxTagLink::query()->get()->map(fn (TaxTagLink $l): array => [$l->transaction_id, $l->set_by, $l->rule_id])->all());

        // On import, marked "by rule".
        $this->imports()->commit($this->ofx($account, [['2026-03-05', '-13.20', 'WALGREENS #3321', 'B1'], ['2026-03-06', '-4.00', 'BLUE BOTTLE', 'B2']], 'mar.ofx'));
        $new = Transaction::query()->where('date', '2026-03-05')->sole();
        $this->assertSame([TaxTagLink::BY_RULE], $new->tagLinks()->pluck('set_by')->all());
        $this->get(route('transactions.edit', $new))->assertSee('Added by the rule “Walgreens is medical”');

        // The rule's "What it did".
        $this->get(route('rules.edit', $rule))->assertSee('Added Medical and dental to 2 items in 2026.')->assertSee('Removed by you from')->assertSee('this rule won\'t add it there again.', false);
        $this->assertSame(0, app(RuleService::class)->applyToPast($rule)['tags']);
    }

    public function test_the_import_review_says_which_tag_each_row_gets_and_what_adds_it(): void
    {
        $account = $this->account();
        $doctor = $this->starter('Health › Doctor');
        $this->tags->suggest($doctor, $this->medical);
        $cvs = app(RuleService::class)->add(['name' => 'CVS is medical', 'match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'CVS/PHARMACY', 'tax_tag_id' => $this->medical->id]);
        app(RuleService::class)->add(['name' => 'Kaiser is a doctor', 'match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'KAISER', 'set_category_id' => $doctor->id]);
        $request = $this->ofx($account, [
            ['2026-11-09', '12.50', 'CVS/PHARMACY #08832 OAKLAND CA RETURN', 'C1'],
            ['2026-11-12', '3184.22', 'BRIGHTLINE LOGISTICS PAYROLL PPD', 'C2'],
            ['2026-11-17', '-30.00', 'KAISER PERMANENTE COPAY OAKLAND CA', 'C3'],
        ]);
        $token = app(PendingImports::class)->put('statement.ofx', $request->bytes, $account->id, 1);

        $x = $this->xpath($this->htmlDocument($this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSee('“By rule” and “by category” say what added each tag')->getContent()));
        $cells = array_map(static fn ($td): string => trim(preg_replace('/\s+/', ' ', $td->textContent)), iterator_to_array($x->query('//td[@data-label="Tax tag"]')));
        $this->assertSame(['Medical and dentalby rule '.$cvs->position.', “CVS is medical”', 'None', 'Medical and dentalby category, Health › Doctor'], array_map(static fn (string $c): string => str_replace(' by', 'by', $c), $cells));

        // And the import does what the review said.
        $this->post(route('imports.pending.commit', $token))->assertRedirect();
        $this->assertSame(
            [['2026-11-09', TaxTagLink::BY_RULE], ['2026-11-17', TaxTagLink::BY_CATEGORY]],
            TaxTagLink::query()->with('transaction')->get()->map(fn (TaxTagLink $l): array => [$l->transaction->date->format('Y-m-d'), $l->set_by])->sortBy(0)->values()->all(),
        );
    }

    public function test_a_categorys_suggested_tag_goes_on_new_items_and_the_past_only_through_the_preview(): void
    {
        $account = $this->account(on: '2025-11-30');
        $doctor = $this->starter('Health › Doctor');
        $past = $this->typed($account, '2025-12-12', '-30.00', 'Kaiser Permanente Copay', $doctor);
        $past2 = $this->typed($account, '2026-01-27', '-30.00', 'Kaiser Permanente Copay', $doctor);
        $removed = $this->typed($account, '2026-02-27', '-185.00', 'Bright Smile Dental', $doctor);
        $this->tags->choose($removed, [$this->medical->id]);
        $this->tags->choose($removed, []);

        $this->put(route('categories.tag.update', $doctor), ['tag' => (string) $this->medical->id])->assertRedirect(route('categories.tag', $doctor));
        $this->assertSame(0, TaxTagLink::query()->count(), 'Setting the suggestion changes no past item.');

        $this->get(route('categories.tag', [$doctor, 'from' => '2026-01-01']))->assertOk()
            ->assertSee('Preview, nothing changed yet')
            ->assertSee('1 past transaction in Health › Doctor from January 1, 2026 has no Medical and dental tag yet, −$30.00 in all:')
            ->assertSee('Tag these 1');
        $this->post(route('categories.tag.past', $doctor), ['from' => '2026-01-01'])->assertSessionHas('status');
        $this->assertSame([$past2->id], TaxTagLink::query()->pluck('transaction_id')->all());
        $this->assertSame(1, $this->tags->applyCategoryPast($doctor->refresh()));
        $this->assertSame(TaxTagLink::BY_CATEGORY, TaxTagLink::query()->where('transaction_id', $past->id)->value('set_by'));
        $this->assertSame(0, TaxTagLink::query()->where('transaction_id', $removed->id)->count(), 'The one the person removed it from is left out.');

        // New: typed in it, put in it (bulk or its page), split into a line in it.
        $typed = $this->typed($account, '2026-03-02', '-30.00', 'Kaiser Permanente Copay', $doctor);
        $this->assertSame([TaxTagLink::BY_CATEGORY], $typed->tagLinks()->pluck('set_by')->all());
        $other = $this->typed($account, '2026-03-03', '-95.00', 'Eastbay Vision');
        $this->post(route('spending.categorize'), ['picked' => [$other->id], 'category' => (string) $doctor->id]);
        $this->assertSame(1, $other->tagLinks()->count());
        $whole = $this->typed($account, '2026-03-04', '-50.00', 'Clinic', $this->starter('Shopping › Household'));
        app(SplitService::class)->split($whole, [new SplitLine($doctor->id, Money::of('-40.00'), null), new SplitLine(null, Money::of('-10.00'), null)]);
        $this->assertSame([1], TaxTagLink::query()->whereIn('transaction_split_id', $whole->splits()->select('id'))->with('line')->get()->map(fn ($l) => $l->line->position)->all());

        // An unchanged save adds nothing back.
        $this->tags->choose($typed, []);
        app(TransactionService::class)->edit($typed->refresh(), ['memo' => 'Copay']);
        $this->assertSame(0, $typed->tagLinks()->count());
    }

    public function test_splitting_moves_tags_to_the_lines_chosen_and_unsplitting_keeps_those_they_share(): void
    {
        $account = $this->account();
        $t = $this->typed($account, '2026-11-18', '-46.87', 'Walgreens');
        $this->tags->choose($t, [$this->medical->id, $this->giving->id]);

        // The split page asks which lines take each tag, all ticked.
        $x = $this->xpath($this->htmlDocument($this->get(route('transactions.split', $t))->assertOk()->assertSee('Which lines take its tax tags')->getContent()));
        $boxes = $x->query('//input[starts-with(@name, "tag_lines[")]');
        $this->assertSame(4, $boxes->length);
        foreach ($boxes as $box) {
            $this->assertTrue($box->hasAttribute('checked'));
        }

        $this->put(route('transactions.update', $t), $this->form($t) + [
            'lines' => [['category' => '', 'amount' => '29.15', 'memo' => 'Prescription'], ['category' => '', 'amount' => '17.72', 'memo' => 'Paper towels and batteries']],
            'tags_for' => 'spread',
            'tag_lines' => [$this->medical->id => ['1'], $this->giving->id => ['1', '2']],
        ])->assertRedirect(route('transactions.edit', $t));

        $lines = TransactionSplit::query()->where('transaction_id', $t->id)->orderBy('position')->get();
        $this->assertSame(0, TaxTagLink::query()->where('transaction_id', $t->id)->count(), 'Never on a split transaction as a whole.');
        $this->assertEqualsCanonicalizing([$this->medical->id, $this->giving->id], $lines[0]->tagLinks()->pluck('tax_tag_id')->all());
        $this->assertSame([$this->giving->id], $lines[1]->tagLinks()->pluck('tax_tag_id')->all());
        $this->assertSame(TaxTagLink::BY_YOU, $lines[0]->tagLinks()->first()->set_by);

        // Saving the lines again keeps each line's tags; its page shows a picker per line.
        $this->put(route('transactions.update', $t), $this->form($t) + [
            'lines' => [['category' => '', 'amount' => '29.15', 'memo' => 'Prescription'], ['category' => '', 'amount' => '17.72', 'memo' => 'Paper towels']],
            'tags_for' => 'lines',
            'line_tags' => [1 => [(string) $this->medical->id, (string) $this->giving->id], 2 => [(string) $this->giving->id]],
        ]);
        $this->assertSame(3, TaxTagLink::query()->count());
        $this->get(route('transactions.edit', $t))->assertSee('Line 1 (Needs a category, $29.15): tax tags')->assertSee('Kept on this line by you');
        $this->assertSame(3, app(TagTotals::class)->items(2026)->count());
        $this->assertSame('$46.87', app(TagTotals::class)->byTag(2026)->firstWhere('tag.id', $this->giving->id)['total']->format());

        // Undo: the tag both lines share stays on the whole; the other goes.
        $this->post(route('transactions.unsplit', $t), ['asked' => '1', 'keep_tags' => '1']);
        $this->assertSame([$this->giving->id], $t->tagLinks()->pluck('tax_tag_id')->all());
    }

    public function test_undoing_a_split_keeps_only_the_tags_every_line_has(): void
    {
        $account = $this->account();
        $t = $this->typed($account, '2026-11-18', '-46.87', 'Walgreens');
        $this->tags->choose($t, [$this->medical->id]);
        app(SplitService::class)->split($t, [new SplitLine(null, Money::of('-29.15'), 'Prescription'), new SplitLine(null, Money::of('-17.72'), 'Batteries')], tagLines: [$this->medical->id => [1]]);

        // On line 1 only: not shared, so the page asks nothing and undoing takes it off.
        $this->get(route('transactions.edit', $t))->assertOk()->assertDontSee('name="keep_tags"', false);
        app(SplitService::class)->unsplit($t->refresh());
        $this->assertSame(0, $t->tagLinks()->count());
    }

    /**
     * A tag taken off a split line stays off: saving the lines again,
     * changing the line's category and back, "Apply to past" for the
     * category and for a rule, and undoing and redoing the split never add
     * it back (Z4, Z6). Line ids change on every save; dismissals go by
     * position, as tags do.
     */
    public function test_a_tag_taken_off_a_split_line_stays_off(): void
    {
        $account = $this->account();
        $doctor = $this->starter('Health › Doctor');
        $household = $this->starter('Shopping › Household');
        $this->tags->suggest($doctor, $this->medical);
        $rule = app(RuleService::class)->add(['name' => 'Clinic is medical', 'match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'CLINIC', 'tax_tag_id' => $this->medical->id]);
        $this->imports()->commit($this->ofx($account, [['2026-03-04', '-50.00', 'EASTBAY CLINIC', 'S1']]));
        $t = Transaction::query()->sole();
        $this->assertSame([TaxTagLink::BY_RULE], $t->tagLinks()->pluck('set_by')->all());

        $lines = fn (): array => [new SplitLine($doctor->id, Money::of('-40.00'), 'Visit'), new SplitLine($household->id, Money::of('-10.00'), 'Tissues')];
        app(SplitService::class)->split($t, $lines(), tagLines: [$this->medical->id => [1]]);
        $first = fn (): TransactionSplit => TransactionSplit::query()->where('transaction_id', $t->id)->where('position', 1)->sole();
        $this->assertSame([$this->medical->id], $first()->tagLinks()->pluck('tax_tag_id')->all());

        // The person takes it off line 1.
        $this->tags->choose($first(), []);
        $onLine = fn (): int => TaxTagLink::query()->whereIn('transaction_split_id', TransactionSplit::query()->where('transaction_id', $t->id)->select('id'))->where('tax_tag_id', $this->medical->id)->count();
        $this->assertSame(0, $onLine());
        $id = $first()->id;

        // Saving the lines again (new ids), and the category changed and back.
        app(SplitService::class)->split($t->refresh(), $lines());
        $this->assertNotSame($id, $first()->id, 'The lines are written again.');
        $this->assertSame(0, $onLine());
        app(SplitService::class)->split($t->refresh(), [new SplitLine($household->id, Money::of('-40.00'), 'Visit'), new SplitLine($household->id, Money::of('-10.00'), 'Tissues')]);
        app(SplitService::class)->split($t->refresh(), $lines());
        $this->assertSame(0, $onLine());
        $this->assertSame(1, TaxTagDismissal::query()->where('transaction_split_id', $first()->id)->count());

        // "Apply to past", for the category and for the rule.
        $this->assertSame(0, $this->tags->applyCategoryPast($doctor->refresh()));
        app(RuleService::class)->applyToPast($rule);
        $this->assertSame(0, $onLine());
        $this->assertSame(0, $t->tagLinks()->count());

        // Undo the split (the whole takes Health › Doctor, the largest line's), then split again.
        app(SplitService::class)->unsplit($t->refresh());
        $this->assertSame($doctor->id, $t->refresh()->category_id);
        $this->assertSame(0, $t->tagLinks()->count(), 'Neither the category nor the rule adds it to the whole.');
        $this->assertSame(0, $this->tags->applyCategoryPast($doctor->refresh()));
        app(RuleService::class)->applyToPast($rule);
        $this->assertSame(0, $t->tagLinks()->count());
        app(SplitService::class)->split($t->refresh(), $lines());
        $this->assertSame(0, $onLine());
        $this->assertSame(0, $this->tags->applyCategoryPast($doctor->refresh()));

        // The person's own choice still wins: ticking it again puts it back.
        $this->tags->choose($first(), [$this->medical->id]);
        $this->assertSame(1, $onLine());
    }

    public function test_bulk_tagging_skips_split_transactions_and_transfers_and_says_so(): void
    {
        $account = $this->account();
        $a = $this->typed($account, '2026-03-02', '-30.00', 'Kaiser');
        $b = $this->typed($account, '2026-03-03', '-20.00', 'Walgreens');
        $split = $this->typed($account, '2026-03-04', '-50.00', 'Costco');
        app(SplitService::class)->split($split, [new SplitLine(null, Money::of('-40.00'), null), new SplitLine(null, Money::of('-10.00'), null)]);
        $transfer = $this->typed($account, '2026-03-05', '-100.00', 'To savings');
        app(TransferService::class)->markWithNewSide($transfer, $this->account('Savings', AccountKind::Savings));

        $x = $this->xpath($this->htmlDocument($this->get(route('spending', ['month' => 'all']))->getContent()));
        $this->assertSame(['Leave as it is', 'Medical and dental', 'Charitable giving'], array_map(static fn ($o): string => trim($o->textContent), iterator_to_array($x->query('//select[@name="tax_tag"]/option'))));
        $this->assertSame(['Add it', 'Remove it'], array_map(static fn ($o): string => trim($o->textContent), iterator_to_array($x->query('//select[@name="tag_do"]/option'))));

        $this->post(route('spending.categorize'), ['picked' => [$a->id, $b->id, $split->id, $transfer->id], 'tax_tag' => (string) $this->medical->id, 'tag_do' => 'add', 'back' => route('spending')])
            ->assertSessionHas('status', 'Added Medical and dental to 2 transactions, set by you.')
            ->assertSessionHas('status_detail', '1 split transaction skipped: tag its lines on its page. 1 transfer skipped: a transfer takes no tag.');
        $this->assertSame([$a->id, $b->id], TaxTagLink::query()->orderBy('transaction_id')->pluck('transaction_id')->all());

        // The filter and the mark.
        $this->get(route('spending', ['month' => 'all', 'tag' => $this->medical->id]))->assertSee('Kaiser')->assertSee('Medical and dental, by you')->assertDontSee('Costco');
        $this->get(route('spending', ['month' => 'all', 'tag' => 'none']))->assertSee('Costco')->assertDontSee('Kaiser');

        $this->post(route('spending.categorize'), ['picked' => [$a->id], 'tax_tag' => (string) $this->medical->id, 'tag_do' => 'remove', 'back' => route('spending')])
            ->assertSessionHas('status', 'Removed Medical and dental from 1 transaction, set by you.');
        $this->assertSame(1, TaxTagDismissal::query()->where('transaction_id', $a->id)->count());
    }

    public function test_moving_to_another_tax_year_needs_a_reason_and_shows_everywhere(): void
    {
        $account = $this->account();
        $t = $this->typed($account, '2027-01-02', '-75.00', 'Eastbay Hospice');
        $this->tags->choose($t, [$this->giving->id]);
        $reason = 'Given at the hospice\'s gala on December 12, 2026; the card was charged January 2';

        $this->put(route('transactions.update', $t), $this->form($t) + ['tags_for' => 'whole', 'tax_tags' => [(string) $this->giving->id], 'tax_year' => '2026', 'tax_reason' => ''])
            ->assertSessionHasErrors('tax_reason');
        $this->assertNull(TaxTagLink::query()->value('tax_year'));

        $this->put(route('transactions.update', $t), $this->form($t) + ['tags_for' => 'whole', 'tax_tags' => [(string) $this->giving->id], 'tax_year' => '2026', 'tax_reason' => $reason])->assertRedirect();
        $this->assertSame([2026, $reason], [TaxTagLink::query()->value('tax_year'), TaxTagLink::query()->value('moved_reason')]);
        $this->assertSame(1, app(TagTotals::class)->items(2026)->count());
        $this->assertSame(0, app(TagTotals::class)->items(2027)->count());

        $this->get(route('transactions.edit', $t))->assertSee('Counts in 2026, moved from 2027.');
        $this->get(route('taxes', ['year' => 2026]))->assertSee('Moved into 2026')->assertSee('moved from 2027')->assertSee('$75.00');
        $this->get(route('taxes', ['year' => 2027]))->assertSee('Dated in 2027, counted in another year');

        // A tag added later counts in the same year; two years away is refused.
        $this->tags->choose($t, [$this->giving->id, $this->medical->id]);
        $this->assertSame([2026, 2026], TaxTagLink::query()->pluck('tax_year')->all());
        $this->expectException(KeepException::class);
        $this->tags->moveYear($t->refresh(), 2025, 'Too far');
    }

    public function test_deleting_a_transaction_takes_its_tags_and_the_history_keeps_them(): void
    {
        $account = $this->account();
        $t = $this->typed($account, '2026-03-02', '-30.00', 'Kaiser');
        $this->tags->choose($t, [$this->medical->id]);
        $id = $t->id;

        app(TransactionService::class)->delete($t);
        $this->assertSame(0, TaxTagLink::query()->count());
        $texts = array_map(static fn (array $e): string => strip_tags((string) $e['text']), Describe::entries(History::of('transaction', $id)));
        $this->assertContains('Deleted. Its tax tag went with it: Medical and dental.', $texts);
    }

    /** @return array<string, mixed> the transaction's own form, as it is */
    private function form(Transaction $t): array
    {
        return [
            'account' => (string) $t->account_id,
            'date' => $t->date->format('Y-m-d'),
            'direction' => $t->amount()->isNegative() ? 'out' : 'in',
            'amount' => $t->amount()->abs()->toPlainString(),
            'payee' => $t->payee,
            'category' => $t->category_id === null ? '' : (string) $t->category_id,
            'memo' => (string) $t->memo,
        ];
    }
}
