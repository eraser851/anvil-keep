<?php

namespace Tests\Feature\Taxes;

use App\History\Describe;
use App\History\History;
use App\Models\TaxManualItem;
use App\Models\TaxPayment;
use App\Models\TaxTag;
use App\Models\TaxTarget;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use App\Taxes\DocumentService;
use App\Taxes\PaymentService;
use App\Taxes\PaymentsYear;
use App\Taxes\PurposeItems;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * Payments, targets, withholding typed from a statement and gifts not in
 * money (Keep 0.6, plan sections C and D; Z11 to Z13; mockups payments,
 * payments-empty, payments-first, payment-record, payment-mismatch,
 * charitable): recorded, changed and removed through the pages, each change
 * in History; a payment's tax year its own field; a linked payment's amount
 * equal to its transaction's money out; a linked transaction deleted or
 * split; "Copy last year's periods"; a year with no target and a year with
 * nothing.
 */
class TaxPaymentsTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    private TaxTag $estimated;

    private TaxTag $giving;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-20 12:00', 'UTC'));
        Carbon::setTestNow(Carbon::parse('2027-01-20 12:00', 'UTC'));
        $this->estimated = app(TagService::class)->add('Estimated payment: federal', TagPurpose::EstimatedPayment);
        $this->giving = app(TagService::class)->add('Charitable giving', TagPurpose::Charitable);
    }

    public function test_a_payment_recorded_from_its_transaction_is_filled_in_linked_and_counts_in_its_own_tax_year(): void
    {
        $checking = $this->account('Everyday Checking');
        $irs = $this->typed($checking, '2027-01-14', '-500.00', 'IRS');
        app(TagService::class)->choose($irs, [$this->estimated->id]);

        // The transaction's page offers it; the form comes filled in, with what links it.
        $this->get(route('transactions.edit', $irs))->assertOk()->assertSee('Record as a payment');
        $this->get(route('taxes.payments', ['year' => 2027]))->assertOk()->assertSee('Not recorded as a payment yet')->assertSee('Record as a payment');
        $form = $this->get(route('taxes.payments.create', ['transaction' => $irs->id, 'year' => 2026]))->assertOk()
            ->assertSee('Linked to IRS, Jan 14, 2027, −$500.00 from Everyday Checking.', false)
            ->assertSee('Tagged Estimated payment: federal.', false)->assertSee('Its date and amount are filled in.')
            ->assertSee("Must equal the linked transaction's money out, \$500.00.", false)
            ->assertSee('value="2027-01-14"', false)->assertSee('value="500.00"', false)->getContent();
        $this->assertStringContainsString('<option value="2026" selected>2026</option>', $form);

        $this->post(route('taxes.payments.store'), [
            'transaction' => $irs->id, 'year' => '2026', 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED,
            'period' => '4th quarter', 'due_on' => '2027-01-15', 'paid_on' => '2027-01-14', 'amount' => '500.00',
        ])->assertRedirect(route('taxes.payments', ['year' => 2026]));

        $payment = TaxPayment::query()->sole();
        $this->assertSame([2026, $irs->id, null, 50000], [$payment->tax_year, $payment->transaction_id, $payment->transaction_split_id, $payment->amount_minor]);

        // It counts in 2026, its tax year, not 2027, its date's.
        $this->assertSame(50000, app(PaymentsYear::class)->byPayee(2026)[0]['total']->minor());
        $this->assertSame([], app(PaymentsYear::class)->byPayee(2027));
        $this->get(route('taxes.payments', ['year' => 2026]))->assertOk()
            ->assertSee('Paid in 2027, for 2026')->assertSee('$0.00 paid in 2026, $500.00 in January 2027')
            ->assertSee('No target typed for 2026.')->assertDontSee('Paid less your target');
        $this->get(route('transactions.edit', $irs))->assertOk()->assertSee('Recorded as a payment')->assertSee('2026, Federal, 4th quarter')->assertDontSee('Record as a payment:');

        // History: on the payment and on the transaction.
        $this->assertSame('tax_payment.added', History::of('tax_payment', $payment->id)->first()->action);
        $this->assertContains('transaction.payment_linked', History::of('transaction', $irs->id)->pluck('action')->all());
        $this->assertNotSame([], Describe::entries(History::of('tax_payment', $payment->id)));
    }

    public function test_a_linked_payment_must_equal_its_transactions_money_out(): void
    {
        $checking = $this->account('Everyday Checking');
        $irs = $this->typed($checking, '2027-01-14', '-500.00', 'IRS');

        $this->from(route('taxes.payments.create', ['transaction' => $irs->id]))->post(route('taxes.payments.store'), [
            'transaction' => $irs->id, 'year' => '2026', 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED,
            'period' => '4th quarter', 'paid_on' => '2027-01-14', 'amount' => '550.00',
        ])->assertRedirect(route('taxes.payments.create', ['transaction' => $irs->id]))
            ->assertSessionHasErrors(['amount' => 'The payment is $550.00; the linked transaction paid $500.00 out. The difference is $50.00.']);
        $this->assertSame(0, TaxPayment::query()->count());

        $this->followingRedirects()->from(route('taxes.payments.create', ['transaction' => $irs->id]))->post(route('taxes.payments.store'), [
            'transaction' => $irs->id, 'year' => '2026', 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED,
            'period' => '4th quarter', 'paid_on' => '2027-01-14', 'amount' => '550.00',
        ])->assertOk()->assertSee('There is a problem.')->assertSee('aria-invalid="true"', false)->assertSee('value="550.00"', false);

        // Money in can't be a payment; a statement's figure can't be linked.
        $refund = $this->typed($checking, '2027-01-15', '20.00', 'IRS');
        $this->post(route('taxes.payments.store'), ['transaction' => $refund->id, 'year' => '2026', 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'paid_on' => '2027-01-15', 'amount' => '20.00'])
            ->assertSessionHasErrors(['form' => "IRS on Jan 15, 2027 is money in, not money out, so it can't be linked as a payment."]);
        $this->assertSame(0, TaxPayment::query()->count());
    }

    public function test_deleting_or_splitting_a_linked_transaction_keeps_the_payment_and_says_so(): void
    {
        $checking = $this->account('Everyday Checking');
        $irs = $this->typed($checking, '2026-10-30', '-500.00', 'IRS');
        $payment = app(PaymentService::class)->record(['tax_year' => 2026, 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => 'October', 'paid_on' => '2026-10-30', 'amount' => Money::of('500.00')], $irs);

        // Split: the payment follows its money to the whole transaction (no line is the same), and keeps it.
        app(SplitService::class)->split($irs, [new SplitLine(null, Money::of('-450.00'), 'Tax'), new SplitLine(null, Money::of('-50.00'), 'Penalty')]);
        $payment->refresh();
        $this->assertSame($irs->id, $payment->transaction_id);
        $this->assertSame(50000, $payment->amount_minor);

        // Changed afterwards, the page says what the transaction shows now; the payment stays as recorded.
        app(SplitService::class)->unsplit($irs->refresh());
        app(TransactionService::class)->edit($irs->refresh(), ['amount' => Money::of('-480.00')]);
        $this->assertSame('$480.00', PaymentsYear::nowShows($payment->refresh())?->format());
        $this->get(route('taxes.payments', ['year' => 2026]))->assertOk()->assertSee('The linked transaction now shows $480.00 out');

        // Deleted: the payment stays, unlinked, and its history says why.
        app(TransactionService::class)->delete($irs->refresh());
        $payment->refresh();
        $this->assertNull($payment->transaction_id);
        $this->assertSame(50000, $payment->amount_minor);
        $this->assertSame(50000, app(PaymentsYear::class)->byPayee(2026)[0]['total']->minor());
        $this->assertContains('tax_payment.unlinked', History::of('tax_payment', $payment->id)->pluck('action')->all());
        $this->get(route('taxes.payments', ['year' => 2026]))->assertOk()->assertSee('Not linked')->assertSee('$500.00');
        $this->get(route('taxes.payments.edit', $payment))->assertOk()->assertSee('Changes to this payment');
    }

    public function test_a_payment_recorded_from_a_split_line_follows_that_line(): void
    {
        $checking = $this->account('Everyday Checking');
        $t = $this->typed($checking, '2026-12-15', '-350.00', 'Tax payments');
        app(SplitService::class)->split($t, [new SplitLine(null, Money::of('-300.00'), 'Federal'), new SplitLine(null, Money::of('-50.00'), 'State')]);
        $line = TransactionSplit::query()->where('transaction_id', $t->id)->where('position', 1)->sole();
        app(TagService::class)->choose($line, [$this->estimated->id]);

        $this->get(route('transactions.edit', $t))->assertOk()->assertSee('Record as a payment, line 1');
        $this->get(route('taxes.payments.create', ['line' => $line->id]))->assertOk()->assertSee('(a split line: Federal)', false)->assertSee("Must equal the linked line's money out, \$300.00.", false);
        $this->post(route('taxes.payments.store'), ['line' => $line->id, 'year' => '2026', 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => 'December', 'paid_on' => '2026-12-15', 'amount' => '300.00'])
            ->assertRedirect(route('taxes.payments', ['year' => 2026]));
        $payment = TaxPayment::query()->sole();
        $this->assertSame([$t->id, $line->id], [$payment->transaction_id, $payment->transaction_split_id]);

        // Splitting again with the same first line: the payment moves to the new line at that place.
        app(SplitService::class)->split($t->refresh(), [new SplitLine(null, Money::of('-300.00'), 'Federal'), new SplitLine(null, Money::of('-40.00'), 'State'), new SplitLine(null, Money::of('-10.00'), 'Fee')]);
        $payment->refresh();
        $new = TransactionSplit::query()->where('transaction_id', $t->id)->where('position', 1)->sole();
        $this->assertSame($new->id, $payment->transaction_split_id);
    }

    public function test_copy_last_years_periods_then_record_one(): void
    {
        foreach ([['Q1', '2026-04-15'], ['Q2', '2026-06-15'], ['Q3', '2026-09-15'], ['Q4', '2027-01-15']] as [$period, $due]) {
            app(PaymentService::class)->record(['tax_year' => 2026, 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => $period, 'due_on' => $due, 'paid_on' => $due, 'amount' => Money::of('400.00')]);
        }

        // 2027 has nothing: the first-time page offers 2026's periods.
        $this->get(route('taxes.payments', ['year' => 2027]))->assertOk()
            ->assertSee('No payments recorded for 2027')->assertSee("Record a payment as you make it, or start from 2026's periods.", false)
            ->assertSee("Copy last year's periods", false)->assertSee('Copy these 4 periods')
            ->assertSee('Copied periods have no amount and no date paid until you record the payment.')->assertSee('Apr 15, 2027');
        // 2025 has nothing and no year before it with payments.
        $this->get(route('taxes.payments', ['year' => 2025]))->assertOk()
            ->assertSee('No payments recorded for 2025')->assertSee('Record estimated payments and payments with an extension as you make them, with the tax year each is for.')
            ->assertDontSee('Copy last year');

        $this->post(route('taxes.payments.copy'), ['year' => '2027'])->assertRedirect(route('taxes.payments', ['year' => 2027]));
        $copied = TaxPayment::query()->where('tax_year', 2027)->orderBy('id')->get();
        $this->assertSame(['Q1', 'Q2', 'Q3', 'Q4'], $copied->pluck('period')->all());
        $this->assertSame(['2027-04-15', '2027-06-15', '2027-09-15', '2028-01-15'], $copied->map(fn ($p) => $p->due_on->format('Y-m-d'))->all());
        $this->assertSame([null, null, null, null], $copied->pluck('amount_minor')->all());
        $this->assertSame(0, app(PaymentsYear::class)->byPayee(2027)[0]['total']->minor());
        $this->get(route('taxes.payments', ['year' => 2027]))->assertOk()->assertSee('Not recorded yet')->assertSee('4 periods not recorded yet')->assertSee('Record the payment');

        // Copying again makes nothing.
        $this->post(route('taxes.payments.copy'), ['year' => '2027'])->assertSessionHas('status', 'Nothing to copy: 2027 already has every period of 2026.');

        // Record the first: a date and an amount, then it counts.
        $first = $copied->first();
        $this->get(route('taxes.payments.edit', $first))->assertOk()->assertSee('Record the payment for Q1');
        $this->put(route('taxes.payments.update', $first), ['year' => '2027', 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => 'Q1', 'due_on' => '2027-04-15', 'paid_on' => '2027-04-14', 'amount' => '450.00'])
            ->assertRedirect(route('taxes.payments', ['year' => 2027]));
        $this->assertSame(45000, app(PaymentsYear::class)->byPayee(2027)[0]['total']->minor());
        $this->put(route('taxes.payments.update', $copied[1]), ['year' => '2027', 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => 'Q2', 'amount' => '450.00'])
            ->assertSessionHasErrors('paid_on');

        $this->assertSame(['copied_from' => 2026], array_intersect_key(History::of('tax_payment', $copied[2]->id)->first()->new_values, ['copied_from' => 1]));
    }

    public function test_a_target_is_typed_changed_and_taken_away_and_paid_less_it_is_a_subtraction(): void
    {
        app(PaymentService::class)->record(['tax_year' => 2026, 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => 'Q4', 'paid_on' => '2026-12-15', 'amount' => Money::of('1600.00')]);
        $this->get(route('taxes.payments.target', ['year' => 2026, 'paid_to' => 'Federal']))->assertOk()->assertSee('Type your target');
        $this->post(route('taxes.payments.target.store'), ['year' => '2026', 'paid_to' => 'Federal', 'amount' => '1,750.00', 'note' => 'From my preparer'])->assertRedirect(route('taxes.payments', ['year' => 2026]));
        $this->get(route('taxes.payments', ['year' => 2026]))->assertOk()->assertSee('Paid less your target')->assertSee('−$150.00')->assertSee('“From my preparer”', false);

        $this->post(route('taxes.payments.target.store'), ['year' => '2026', 'paid_to' => 'Federal', 'amount' => '1,500.00'])->assertRedirect();
        $this->assertSame('$100.00', app(PaymentsYear::class)->byPayee(2026)[0]['difference']->format());
        $this->post(route('taxes.payments.target.store'), ['year' => '2026', 'paid_to' => 'Federal', 'amount' => '0'])->assertSessionHasErrors('amount');

        $target = TaxTarget::query()->sole();
        $this->get(route('taxes.payments.target', ['year' => 2026, 'paid_to' => 'Federal']))->assertOk()->assertSee('Change your target')->assertSee('Changes to this target');
        $this->delete(route('taxes.payments.target.destroy', $target))->assertRedirect(route('taxes.payments', ['year' => 2026]));
        $this->assertSame(0, TaxTarget::query()->count());
        $this->assertSame(['tax_target.set', 'tax_target.set', 'tax_target.removed'], History::of('tax_target', $target->id)->reverse()->pluck('action')->values()->all());
        $this->get(route('taxes.payments', ['year' => 2026]))->assertOk()->assertDontSee('Paid less your target');
    }

    public function test_withholding_typed_from_a_statement_is_listed_apart_and_a_payment_can_be_removed(): void
    {
        $this->get(route('taxes.payments.create', ['year' => 2026, 'statement' => 1]))->assertOk()->assertSee('Withholding from a statement');
        $this->post(route('taxes.payments.store'), ['year' => '2026', 'paid_to' => 'State', 'kind' => TaxPayment::OTHER, 'from_statement' => '1', 'amount' => '210.00', 'note' => 'Box 17'])
            ->assertRedirect(route('taxes.payments', ['year' => 2026]));
        $statement = TaxPayment::query()->sole();
        $this->assertTrue($statement->from_statement);
        $this->assertNull($statement->paid_on);
        $this->assertSame([], app(PaymentsYear::class)->byPayee(2026));
        $this->assertSame(21000, app(PaymentsYear::class)->fromStatements(2026)['total']->minor());
        $this->get(route('taxes.payments', ['year' => 2026]))->assertOk()->assertSee('Typed from a statement')->assertSee('Box 17')->assertSee('in no total with the tagged lines');
        $this->get(route('taxes', ['year' => 2026]))->assertOk()->assertSee('Typed from a statement, listed apart')->assertSee('$210.00');

        $this->delete(route('taxes.payments.destroy', $statement))->assertRedirect(route('taxes.payments', ['year' => 2026]));
        $this->assertSame(0, TaxPayment::query()->count());
        $this->assertSame(['tax_payment.added', 'tax_payment.removed'], History::of('tax_payment', $statement->id)->reverse()->pluck('action')->values()->all());
    }

    /** The line under Withholding ends in a full stop, with the statements in the vault named when there are any. */
    public function test_the_withholding_line_names_the_wage_statements_in_the_vault(): void
    {
        $withheld = app(TagService::class)->add('Withholding: federal', TagPurpose::Withholding);
        $paycheck = $this->typed($this->account('Everyday Checking'), '2026-12-15', '1700.00', 'An employer');
        app(SplitService::class)->split($paycheck, [new SplitLine(null, Money::of('2000.00'), 'Gross pay'), new SplitLine(null, Money::of('-300.00'), 'Federal')]);
        app(TagService::class)->choose(TransactionSplit::query()->where('transaction_id', $paycheck->id)->where('position', 2)->sole(), [$withheld->id]);

        $line = function (): string {
            $html = $this->get(route('taxes.payments', ['year' => 2026]))->assertOk()->assertDontSee('@endif')->getContent();
            $p = $this->xpath($this->htmlDocument($html))->query('//p[starts-with(normalize-space(.), "Only lines that carry a Withholding tag count.")]');
            $this->assertSame(1, $p->length);

            return (string) preg_replace('/\s+/', ' ', trim($p->item(0)->textContent));
        };

        $this->assertStringEndsWith('in no total here. Your wage statement is the record.', $line());

        $documents = app(DocumentService::class);
        foreach (['Wage statement, An employer', 'Wage statement, Another employer'] as $title) {
            $document = $documents->add(['tax_year' => 2026, 'title' => $title, 'kind' => 'wage_statement', 'from' => null, 'received_on' => '2027-01-16', 'note' => null], 'statement.pdf', $this->receiptPdf($title));
            $documents->link($document, [], [$withheld->id]);
        }

        $this->assertStringEndsWith('Your wage statement is the record: Wage statement, An employer, Wage statement, Another employer.', $line());
    }

    public function test_a_gift_not_in_money_is_added_changed_and_removed(): void
    {
        $this->get(route('taxes.charitable', ['year' => 2026]))->assertOk()->assertSee('No gift not in money typed for 2026.')->assertSee('Add a gift not in money');
        $this->get(route('taxes.gifts.create', ['year' => 2026]))->assertOk()->assertSee("Keep doesn't value anything.", false);
        $this->post(route('taxes.gifts.store'), ['year' => '2026', 'tag' => (string) $this->giving->id, 'date' => '2026-09-12', 'recipient' => 'Alameda Clothing Closet', 'description' => 'Two bags of clothing', 'amount' => '85.00'])
            ->assertRedirect(route('taxes.charitable', ['year' => 2026]));
        $gift = TaxManualItem::query()->sole();
        $this->assertSame(8500, app(PurposeItems::class)->charitable(2026)['not_in_money']->minor());
        $this->get(route('taxes.charitable', ['year' => 2026]))->assertOk()->assertSee('Two bags of clothing')->assertSee('$85.00');
        $this->get(route('taxes', ['year' => 2026]))->assertOk()->assertSee('Not in money, the value you stated');

        // Refused plainly: no value, a tag that isn't for charitable giving.
        $other = app(TagService::class)->add('Childcare', TagPurpose::Other);
        $this->post(route('taxes.gifts.store'), ['year' => '2026', 'tag' => (string) $this->giving->id, 'date' => '2026-09-12', 'recipient' => 'X', 'description' => 'Y', 'amount' => '0'])->assertSessionHasErrors('amount');
        $this->post(route('taxes.gifts.store'), ['year' => '2026', 'tag' => (string) $other->id, 'date' => '2026-09-12', 'recipient' => 'X', 'description' => 'Y', 'amount' => '5'])->assertSessionHasErrors('tag');
        $this->post(route('taxes.gifts.store'), ['year' => '2026', 'tag' => (string) $this->giving->id, 'recipient' => 'X', 'description' => 'Y', 'amount' => '5'])->assertSessionHasErrors('date');

        $this->put(route('taxes.gifts.update', $gift), ['year' => '2026', 'tag' => (string) $this->giving->id, 'date' => '2026-09-12', 'recipient' => 'Alameda Clothing Closet', 'description' => 'Three bags of clothing', 'amount' => '95.00'])
            ->assertRedirect(route('taxes.charitable', ['year' => 2026]));
        $this->assertSame([9500, 'Three bags of clothing'], [$gift->refresh()->amount_minor, $gift->description]);
        $this->get(route('taxes.gifts.edit', $gift))->assertOk()->assertSee('Changes to this gift');

        $this->delete(route('taxes.gifts.destroy', $gift))->assertRedirect(route('taxes.charitable', ['year' => 2026]));
        $this->assertSame(0, TaxManualItem::query()->count());
        $this->assertSame(['tax_manual_item.added', 'tax_manual_item.edited', 'tax_manual_item.removed'], History::of('tax_manual_item', $gift->id)->reverse()->pluck('action')->values()->all());
    }

    public function test_a_year_with_nothing_and_the_lists_empty_states(): void
    {
        $this->get(route('taxes', ['year' => 2025]))->assertOk()->assertSee('Nothing for 2025 yet')->assertSee('Choose tags')->assertSee('Record a payment');
        $this->get(route('taxes.medical', ['year' => 2025]))->assertOk()->assertSee('No medical items in 2025');
        $this->get(route('taxes.income', ['year' => 2025]))->assertOk()->assertSee('No money in for 2025');
        $this->get(route('taxes.gains', ['year' => 2025]))->assertOk()->assertSee('No sales in 2025')->assertDontSee('Show 20');
        $this->get(route('taxes.payments.paychecks', ['year' => 2025]))->assertOk()->assertSee('No line with a Withholding tag counts in 2025.');

        // A payment alone makes the year something, and its year appears in the picker.
        app(PaymentService::class)->record(['tax_year' => 2024, 'paid_to' => 'State', 'kind' => TaxPayment::EXTENSION, 'paid_on' => '2025-04-15', 'amount' => Money::of('300.00')]);
        $page = $this->get(route('taxes', ['year' => 2024]))->assertOk()->assertDontSee('Nothing for 2024 yet')->assertSee('Payments, state (1)')->getContent();
        $this->assertStringContainsString('<option value="2024" selected>2024</option>', $page);
        $this->assertStringContainsString('<option value="2024"', $this->get(route('taxes.payments'))->getContent());

        // A medical refund alone: a minus, lowering the total below zero, said plainly.
        $medical = app(TagService::class)->add('Medical and dental', TagPurpose::Medical);
        $refund = $this->typed($this->account(), '2026-11-09', '12.50', 'CVS/Pharmacy');
        app(TagService::class)->choose($refund, [$medical->id]);
        $this->assertSame(-1250, app(PurposeItems::class)->medical(2026)['total']->minor());
        $this->get(route('taxes.medical', ['year' => 2026]))->assertOk()->assertSee('−$12.50')->assertSee('includes a refund of $12.50');
        $this->assertSame(Transaction::query()->count(), 1);
    }
}
