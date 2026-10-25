<?php

namespace Tests\Feature\Transactions;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Categories\CategoryService;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Category;
use App\Models\RememberedDeletion;
use App\Models\Transaction;
use App\Money\AmountEntry;
use App\Money\Money;
use App\Support\KeepException;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

class TransactionServiceTest extends TestCase
{
    use RunsOnEngines;

    private Account $checking;

    protected function setUp(): void
    {
        parent::setUp();
        app(CategoryService::class)->installStarterSet();
        $this->checking = app(AccountService::class)->add('Everyday Checking', AccountKind::Checking, Money::of('3046.32'), '2026-09-30');
    }

    private function transactions(): TransactionService
    {
        return app(TransactionService::class);
    }

    private function category(string $name): Category
    {
        return Category::query()->where('name', $name)->firstOrFail();
    }

    public function test_a_typed_transaction_is_stored_signed_and_recorded(): void
    {
        $this->travelTo('2026-10-19 10:30:00');

        $check = $this->transactions()->add(
            $this->checking,
            '2026-10-19',
            AmountEntry::read(AmountEntry::OUT, '120.00'),
            'Riverside Piano Studio',
            $this->category('Lessons')->id,
            'Check 1043, October lessons',
        );

        $this->assertSame(-12000, $check->amount_minor);
        $this->assertSame(Transaction::TYPED, $check->source);
        $this->assertNull($check->bank_text);

        $entry = History::of('transaction', $check->id)->sole();
        $this->assertSame(Action::TRANSACTION_ADDED, $entry->action);
        $this->assertSame('-120.00', $entry->new_values['amount']);
        $this->assertSame('Kids › Lessons', $entry->new_values['category']);
        $this->assertSame('2026-10-19 10:30', $entry->happened_at->format('Y-m-d H:i'));
    }

    public function test_a_transaction_on_or_before_the_opening_date_is_refused(): void
    {
        $this->expectException(KeepException::class);
        $this->expectExceptionMessage("Everyday Checking's opening balance is its balance at the end of September 30, 2026");

        $this->transactions()->add($this->checking, '2026-09-30', Money::of('-5'), 'Coffee');
    }

    public function test_zero_and_an_empty_payee_are_refused(): void
    {
        foreach ([[Money::zero(), 'Coffee', 'An amount of zero changes nothing'], [Money::of('-5'), '   ', 'Enter a payee']] as [$amount, $payee, $reason]) {
            try {
                $this->transactions()->add($this->checking, '2026-10-03', $amount, $payee);
                $this->fail("{$reason} was not refused.");
            } catch (KeepException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function test_an_edit_keeps_what_each_field_was_and_became(): void
    {
        $coffee = $this->transactions()->add($this->checking, '2026-10-03', Money::of('-6.45'), 'STARBUCKS STORE 08812');

        $this->transactions()->edit($coffee, [
            'payee' => 'Starbucks',
            'amount' => Money::of('-6.95'),
            'category_id' => $this->category('Dining out')->id,
            'memo' => '',
        ]);

        $entry = History::of('transaction', $coffee->id)->first();
        $this->assertSame(Action::TRANSACTION_EDITED, $entry->action);
        $this->assertSame(['amount' => '-6.45', 'payee' => 'STARBUCKS STORE 08812', 'category_id' => null, 'category' => null], $entry->old_values);
        $this->assertSame(['amount' => '-6.95', 'payee' => 'Starbucks', 'category_id' => $this->category('Dining out')->id, 'category' => 'Food › Dining out'], $entry->new_values);

        // An edit that changes nothing writes nothing.
        $this->transactions()->edit($coffee->refresh(), ['payee' => 'Starbucks']);
        $this->assertCount(2, History::of('transaction', $coffee->id));
    }

    public function test_an_edit_can_move_a_transaction_to_another_account_with_the_same_rules(): void
    {
        $savings = app(AccountService::class)->add('Joint Savings', AccountKind::Savings, Money::of('12250'), '2026-10-10');
        $coffee = $this->transactions()->add($this->checking, '2026-10-03', Money::of('-6.45'), 'Coffee');

        try {
            $this->transactions()->edit($coffee, ['account_id' => $savings->id]);
            $this->fail('A transaction was moved to before an opening date.');
        } catch (KeepException $e) {
            $this->assertStringContainsString("Joint Savings's opening balance", $e->getMessage());
        }

        $this->transactions()->edit($coffee, ['account_id' => $savings->id, 'date' => '2026-10-12']);
        $this->assertSame($savings->id, $coffee->refresh()->account_id);
    }

    public function test_categories_are_set_in_bulk_as_one_batch_and_transfers_are_left_out(): void
    {
        $a = $this->transactions()->add($this->checking, '2026-10-04', Money::of('-62.18'), 'SAFEWAY');
        $b = $this->transactions()->add($this->checking, '2026-10-07', Money::of('-71.06'), 'TRADER JOE S');
        $savings = app(AccountService::class)->add('Joint Savings', AccountKind::Savings, Money::zero(), '2026-09-30');
        $transfer = app(TransferService::class)->add($this->checking, $savings, '2026-10-04', Money::of('400'));

        $result = $this->transactions()->categorize([$a->id, $b->id, $transfer->id], $this->category('Groceries')->id);

        $this->assertSame(2, $result['changed']);
        $this->assertSame(1, $result['transfers']);
        $this->assertSame(2, History::batchSize($result['batch']));
        $this->assertNull($transfer->refresh()->category_id);
    }

    public function test_deleting_an_imported_transaction_is_recorded_and_remembered(): void
    {
        $imported = Transaction::query()->create([
            'account_id' => $this->checking->id,
            'date' => '2026-10-18',
            'amount_minor' => -21358,
            'payee' => 'Costco',
            'bank_text' => 'COSTCO WHSE #0123 SAN LEANDRO CA',
            'source' => Transaction::IMPORTED,
        ]);

        $preview = $this->transactions()->deletePreview($imported);
        $this->assertSame(['$2,832.74', '$3,046.32'], [$preview['balance_before']->format(), $preview['balance_after']->format()]);

        $this->transactions()->delete($imported);

        $this->assertNull($imported->fresh());
        $entry = History::of('transaction', $imported->id)->first();
        $this->assertSame(Action::TRANSACTION_DELETED, $entry->action);
        $this->assertSame('Costco', $entry->old_values['payee']);
        $this->assertNull($entry->new_values);

        $memory = RememberedDeletion::query()->sole();
        $this->assertSame(['2026-10-18', -21358, 'COSTCO WHSE #0123 SAN LEANDRO CA'], [$memory->date->format('Y-m-d'), $memory->amount_minor, $memory->bank_text]);
    }

    public function test_deleting_a_typed_transaction_is_not_remembered(): void
    {
        $typed = $this->transactions()->add($this->checking, '2026-10-19', Money::of('-120'), 'Riverside Piano Studio');
        $this->transactions()->delete($typed);

        $this->assertSame(0, RememberedDeletion::query()->count());
    }

    public function test_changing_a_transfers_amount_changes_the_side_keep_added(): void
    {
        $savings = app(AccountService::class)->add('Joint Savings', AccountKind::Savings, Money::zero(), '2026-09-30');
        $out = app(TransferService::class)->add($this->checking, $savings, '2026-10-04', Money::of('400'));

        $this->transactions()->edit($out, ['amount' => Money::of('-450')]);

        $this->assertSame(45000, $out->refresh()->peer->amount_minor);

        try {
            $this->transactions()->edit($out, ['category_id' => $this->category('Groceries')->id]);
            $this->fail('A transfer was given a category.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('it takes no category', $e->getMessage());
        }
    }
}
