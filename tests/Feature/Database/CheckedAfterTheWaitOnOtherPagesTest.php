<?php

namespace Tests\Feature\Database;

use App\Accounts\AccountKind;
use App\Budget\BudgetService;
use App\History\Action;
use App\Invest\Prices;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Account;
use App\Models\BudgetRollover;
use App\Models\Goal;
use App\Models\GoalEntry;
use App\Models\HistoryEntry;
use App\Models\PlannedItem;
use App\Models\RecurringItem;
use App\Models\StoredFile;
use App\Models\TaxDocument;
use App\Models\TaxTag;
use App\Models\TaxTarget;
use App\Money\Money;
use App\Money\Price;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\Goals\GoalService;
use App\Recurring\RecurringService;
use App\Recurring\Rhythm;
use App\Settings\HouseholdSettings;
use App\Taxes\DocumentService;
use App\Taxes\PaymentService;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\PlaysAnotherSave;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * Keep 0.6: CheckedAfterTheWaitTest for the small saves of the budget, bills,
 * goals, cash-flow and Taxes pages, and for a price typed by hand.
 */
class CheckedAfterTheWaitOnOtherPagesTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use PlaysAnotherSave;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
    }

    /** A gym at $45.00 on the 20th of each month, next on October 20. */
    private function gym(?Account $account = null): RecurringItem
    {
        return app(RecurringService::class)->add([
            'name' => 'Gym', 'kind' => RecurringItem::BILL, 'account_id' => ($account ?? $this->account())->id,
            'rhythm' => Rhythm::Monthly, 'amount' => Money::of('-45'), 'next_date' => '2026-10-20',
        ]);
    }

    private function registration(?Account $account = null, string $name = 'Car registration'): PlannedItem
    {
        return app(PlannedItems::class)->add(['name' => $name, 'account_id' => ($account ?? $this->account())->id, 'amount' => Money::of('-120'), 'date' => '2026-10-22']);
    }

    private function trip(): Goal
    {
        return app(GoalService::class)->add(['name' => 'Trip', 'target' => Money::of('900'), 'money' => Goal::BY_HAND]);
    }

    private function entry(): GoalEntry
    {
        return app(GoalService::class)->addEntry($this->trip(), '2026-10-01', Money::of('50'), 'First');
    }

    private function document(string $text = 'Synthetic letter'): TaxDocument
    {
        return app(DocumentService::class)->add(['tax_year' => 2026, 'title' => 'A letter', 'kind' => 'letter', 'from' => null, 'received_on' => '2026-10-02', 'note' => null], 'letter.pdf', $this->receiptPdf($text));
    }

    /** A row copied from last year's list, with no file yet. */
    private function expected(): TaxDocument
    {
        return TaxDocument::query()->create(['tax_year' => 2026, 'title' => 'A letter', 'kind' => 'letter', 'expected' => true]);
    }

    private function addFile(TaxDocument $row, string $text): TaxDocument
    {
        return app(DocumentService::class)->add(['tax_year' => 2026, 'title' => 'A letter', 'kind' => 'letter', 'from' => null, 'received_on' => '2026-10-24', 'note' => null], 'letter.pdf', $this->receiptPdf($text), $row);
    }

    private function target(): TaxTarget
    {
        return app(PaymentService::class)->setTarget(2026, 'Federal', Money::of('4000'), null);
    }

    private function medical(): TaxTag
    {
        return app(TagService::class)->add('Medical', TagPurpose::Medical);
    }

    private function entries(string $action): int
    {
        return HistoryEntry::query()->where('action', $action)->count();
    }

    /** @return array<string, mixed>|null what the last entry of this kind says it was before */
    private function was(string $action): ?array
    {
        return HistoryEntry::query()->where('action', $action)->orderByDesc('id')->firstOrFail()->old_values;
    }

    // ---------------------------------------------------------------------
    // The turn itself

    /** @return array<string, array{0: Closure(self): Closure}> each save, prepared and given back to run */
    public static function savesThatTakeATurn(): array
    {
        return [
            'an account in cash flow' => [static function (self $t): Closure {
                $account = $t->account();

                return fn () => app(CashFlow::class)->saveAccount($account, true, Money::of('200'), true);
            }],
            'a category\'s rollover' => [static function (self $t): Closure {
                $category = $t->starter('Food › Groceries');

                return fn () => app(BudgetService::class)->setRollover($category, true);
            }],
            'the budget\'s mode' => [static fn (self $t): Closure => fn () => app(BudgetService::class)->setMode(HouseholdSettings::ENVELOPE)],
            'linking a one-time item' => [static function (self $t): Closure {
                $account = $t->account();
                $item = $t->registration($account);
                $paid = $t->typed($account, '2026-10-22', '-120', 'County clerk');

                return fn () => app(PlannedItems::class)->link($item, $paid);
            }],
            'deleting a one-time item' => [static function (self $t): Closure {
                $item = $t->registration();

                return fn () => app(PlannedItems::class)->delete($item);
            }],
            'a goal\'s status' => [static function (self $t): Closure {
                $goal = $t->trip();

                return fn () => app(GoalService::class)->setStatus($goal, Goal::REACHED);
            }],
            'deleting a goal' => [static function (self $t): Closure {
                $goal = $t->trip();

                return fn () => app(GoalService::class)->delete($goal);
            }],
            'removing a goal\'s entry' => [static function (self $t): Closure {
                $entry = $t->entry();

                return fn () => app(GoalService::class)->deleteEntry($entry);
            }],
            'dismissing what repeats' => [static fn (self $t): Closure => fn () => app(RecurringService::class)->dismiss('Pine Gym', 'out', Rhythm::Monthly)],
            'cancelling a bill' => [static function (self $t): Closure {
                $item = $t->gym();

                return fn () => app(RecurringService::class)->cancel($item, '2026-10-24');
            }],
            'flagging a bill for review' => [static function (self $t): Closure {
                $item = $t->gym();

                return fn () => app(RecurringService::class)->setReview($item, true);
            }],
            'deleting a bill' => [static function (self $t): Closure {
                $item = $t->gym();

                return fn () => app(RecurringService::class)->delete($item);
            }],
            'skipping a bill\'s date' => [static function (self $t): Closure {
                $item = $t->gym();

                return fn () => app(RecurringService::class)->skip($item, '2026-10-20');
            }],
            'undoing a skip' => [static function (self $t): Closure {
                $item = $t->gym();
                app(RecurringService::class)->skip($item, '2026-10-20');

                return fn () => app(RecurringService::class)->unskip($item, '2026-10-20');
            }],
            'marking a bill\'s date paid' => [static function (self $t): Closure {
                $account = $t->account();
                $item = $t->gym($account);
                $paid = $t->typed($account, '2026-10-21', '-60', 'Pine Gym');

                return fn () => app(RecurringService::class)->markPaid($item, '2026-10-20', $paid);
            }],
            'changing a document' => [static function (self $t): Closure {
                $document = $t->document();

                return fn () => app(DocumentService::class)->update($document, ['tax_year' => 2026, 'title' => 'Another title', 'kind' => 'letter', 'from' => null, 'received_on' => null]);
            }],
            'removing a document' => [static function (self $t): Closure {
                $document = $t->document();

                return fn () => app(DocumentService::class)->remove($document);
            }],
            'bringing a document back' => [static function (self $t): Closure {
                $document = $t->document();
                app(DocumentService::class)->remove($document);

                return fn () => app(DocumentService::class)->restore($document);
            }],
            'taking a target away' => [static function (self $t): Closure {
                $target = $t->target();

                return fn () => app(PaymentService::class)->removeTarget($target);
            }],
            'retiring a tag' => [static function (self $t): Closure {
                $tag = $t->medical();

                return fn () => app(TagService::class)->retire($tag);
            }],
            'bringing a tag back' => [static function (self $t): Closure {
                $tag = $t->medical();
                app(TagService::class)->retire($tag);

                return fn () => app(TagService::class)->restore($tag);
            }],
            'a price typed by hand' => [static function (self $t): Closure {
                $id = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock)->id;

                return fn () => app(Prices::class)->add($id, '2026-10-01', Price::of('50'));
            }],
        ];
    }

    #[DataProvider('savesThatTakeATurn')]
    public function test_a_small_save_takes_its_turn_before_it_reads_anything(Closure $prepare): void
    {
        $this->assertTakesItsTurnFirst($prepare($this));
    }

    /** Its file is stored first, so nobody waits while it is encrypted; then the row's save takes its turn. */
    public function test_adding_a_documents_file_takes_its_turn_once_the_file_is_stored(): void
    {
        $row = $this->expected();

        $this->assertTakesItsTurnFirst(fn () => $this->addFile($row, 'One'), sinceItBegan: true);
        $this->assertNotNull($row->fresh()->stored_file_id);
    }

    public function test_a_documents_file_is_stored_first_and_its_row_changed_in_turn(): void
    {
        $row = $this->expected();
        $this->whileItWaits(function (): void {
            $this->assertSame(1, StoredFile::query()->count());
            TaxDocument::query()->update(['title' => 'Letter from the county', 'note' => 'Keep the envelope']);
        });

        $saved = $this->addFile($row, 'One');

        // The row's own title and note, as they are by then, not as the page had them.
        $this->assertSame(['Letter from the county', 'Keep the envelope', false], [$saved->fresh()->title, $saved->fresh()->note, $saved->fresh()->expected]);
        $this->assertSame('2026-10-24', $saved->fresh()->received_on?->format('Y-m-d'));
        $this->assertSame('Letter from the county', $this->was(Action::TAX_DOCUMENT_ADDED)['title']);
    }

    // ---------------------------------------------------------------------
    // Cash flow and the budget

    public function test_an_accounts_line_is_worked_out_from_the_kind_it_has_by_then(): void
    {
        $account = $this->account();
        $this->whileItWaits(fn () => DB::table('accounts')->where('id', $account->id)->update(['kind' => AccountKind::Savings->value, 'cushion_minor' => 7500]));

        app(CashFlow::class)->saveAccount($account, true, Money::of('200'), true);

        // For checking "counted" is what its kind says, and is stored as nothing; for savings it is a choice.
        $this->assertTrue($account->fresh()->in_cash_flow);
        $this->assertSame('75.00', $this->was(Action::CASH_FLOW_ACCOUNT)['cushion']);
    }

    public function test_choosing_the_accounts_keeps_a_cushion_saved_meanwhile(): void
    {
        $account = $this->account('Rainy day', AccountKind::Savings);
        $this->whileItWaits(fn () => DB::table('accounts')->where('id', $account->id)->update(['cushion_minor' => 7500]));

        $this->post(route('cash-flow.accounts'), ['in_cash_flow' => [$account->id]])->assertSessionHasNoErrors();

        $this->assertSame([true, 7500], [$account->fresh()->in_cash_flow, $account->fresh()->cushion_minor]);
    }

    public function test_saving_a_cushion_keeps_the_choice_made_meanwhile(): void
    {
        $account = $this->account('Rainy day', AccountKind::Savings);
        $this->whileItWaits(fn () => DB::table('accounts')->where('id', $account->id)->update(['in_cash_flow' => true]));

        $this->post(route('cash-flow.line', $account), ['cushion' => '200', 'warn' => '1'])->assertSessionHasNoErrors();

        $this->assertSame([true, 20000], [$account->fresh()->in_cash_flow, $account->fresh()->cushion_minor]);
    }

    public function test_a_rollover_turned_on_twice_is_on_once(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $this->whileItWaits(fn () => BudgetRollover::query()->create(['category_id' => $groceries->id]));

        app(BudgetService::class)->setRollover($groceries, true);

        $this->assertSame([1, 0], [BudgetRollover::query()->count(), $this->entries(Action::BUDGET_ROLLOVER)]);
    }

    public function test_a_mode_chosen_twice_is_recorded_once(): void
    {
        $this->whileItWaits(fn () => app(HouseholdSettings::class)->setBudgetMode(HouseholdSettings::ENVELOPE));

        app(BudgetService::class)->setMode(HouseholdSettings::ENVELOPE);

        $this->assertSame(0, $this->entries(Action::BUDGET_MODE));
    }

    /** Amounts, rollovers and the mode: one turn, so a save that is stopped has kept none of them. */
    public function test_the_budget_form_is_one_save(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $began = 0;
        Event::listen(TransactionBeginning::class, static function (TransactionBeginning $event) use (&$began): void {
            $began += $event->connection->transactionLevel() === 1 ? 1 : 0;
        });

        $this->post(route('budget.setup.store'), ['month' => '2026-11', 'amount' => [$groceries->id => '400'], 'rollover' => [$groceries->id], 'mode' => HouseholdSettings::ENVELOPE])->assertSessionHasNoErrors();

        $this->assertSame([1, 1, HouseholdSettings::ENVELOPE], [$began, BudgetRollover::query()->count(), app(HouseholdSettings::class)->budgetMode()]);
    }

    // ---------------------------------------------------------------------
    // One-time items and goals

    public function test_a_one_time_item_is_not_linked_to_what_paid_another_meanwhile(): void
    {
        $account = $this->account();
        [$item, $other] = [$this->registration($account), $this->registration($account, 'Boat registration')];
        $paid = $this->typed($account, '2026-10-22', '-120', 'County clerk');
        $this->whileItWaits(fn () => PlannedItem::query()->whereKey($other->id)->update(['transaction_id' => $paid->id]));

        $this->assertRefused('That transaction already pays another one-time item.', fn () => app(PlannedItems::class)->link($item, $paid));
    }

    public function test_a_one_time_item_is_not_linked_to_a_transaction_turned_round_meanwhile(): void
    {
        $account = $this->account();
        $item = $this->registration($account);
        $paid = $this->typed($account, '2026-10-22', '-120', 'County clerk');
        $this->whileItWaits(fn () => DB::table('transactions')->where('id', $paid->id)->update(['amount_minor' => 12000]));

        $this->assertRefused('Choose money out.', fn () => app(PlannedItems::class)->link($item, $paid));
        $this->assertNull(PlannedItem::query()->sole()->transaction_id);
    }

    public function test_a_one_time_item_made_money_in_meanwhile_is_not_linked_to_money_out(): void
    {
        $account = $this->account();
        $item = $this->registration($account);
        $paid = $this->typed($account, '2026-10-22', '-120', 'County clerk');
        $this->whileItWaits(fn () => PlannedItem::query()->update(['amount_minor' => 12000]));

        $this->assertRefused('Choose money in.', fn () => app(PlannedItems::class)->link($item, $paid));
    }

    public function test_a_deleted_one_time_item_is_recorded_as_it_was_by_then(): void
    {
        $item = $this->registration();
        $this->whileItWaits(fn () => PlannedItem::query()->update(['name' => 'Boat registration']));

        app(PlannedItems::class)->delete($item);

        $this->assertSame('Boat registration', $this->was(Action::PLANNED_DELETED)['name']);
    }

    public function test_a_one_time_item_deleted_meanwhile_is_not_found(): void
    {
        $item = $this->registration();
        $this->whileItWaits(fn () => DB::table('planned_items')->delete());

        $this->expectException(ModelNotFoundException::class);
        app(PlannedItems::class)->delete($item);
    }

    public function test_a_goal_reached_twice_is_recorded_once(): void
    {
        $goal = $this->trip();
        $this->whileItWaits(fn () => Goal::query()->update(['status' => Goal::REACHED]));

        app(GoalService::class)->setStatus($goal, Goal::REACHED);

        $this->assertSame(0, $this->entries(Action::GOAL_STATUS));
    }

    public function test_a_deleted_goal_is_recorded_as_it_was_by_then(): void
    {
        $goal = $this->trip();
        $this->whileItWaits(fn () => Goal::query()->update(['name' => 'Long trip']));

        app(GoalService::class)->delete($goal);

        $this->assertSame('Long trip', $this->was(Action::GOAL_DELETED)['name']);
    }

    public function test_a_removed_entry_is_recorded_as_it_was_by_then(): void
    {
        $entry = $this->entry();
        $this->whileItWaits(fn () => GoalEntry::query()->update(['amount_minor' => 7500]));

        app(GoalService::class)->deleteEntry($entry);

        $this->assertSame('75.00', $this->was(Action::GOAL_ENTRY_DELETED)['amount']);
    }

    // ---------------------------------------------------------------------
    // Bills and what repeats

    public function test_a_proposal_dismissed_twice_is_dismissed_once(): void
    {
        $this->whileItWaits(fn () => DB::table('recurring_dismissals')->insert(['payee' => 'Pine Gym', 'direction' => 'out', 'dismissed_at' => '2026-10-24 11:59:00']));

        $this->post(route('recurring.dismiss'), ['payee' => 'Pine Gym', 'direction' => 'out'])->assertRedirect(route('recurring.index'));

        $this->assertSame(1, DB::table('recurring_dismissals')->count());
    }

    public function test_a_bill_cancelled_meanwhile_keeps_the_day_it_was_cancelled(): void
    {
        $gym = $this->gym();
        $this->whileItWaits(fn () => RecurringItem::query()->update(['status' => RecurringItem::CANCELLED, 'cancelled_on' => '2026-10-23', 'next_date' => null]));

        app(RecurringService::class)->cancel($gym, '2026-10-24');

        $this->assertSame(['2026-10-23', 0], [$gym->fresh()->cancelled_on?->format('Y-m-d'), $this->entries(Action::RECURRING_CANCELLED)]);
    }

    public function test_a_bill_flagged_twice_is_recorded_once(): void
    {
        $gym = $this->gym();
        $this->whileItWaits(fn () => RecurringItem::query()->update(['review' => true]));

        app(RecurringService::class)->setReview($gym, true);

        $this->assertSame(0, $this->entries(Action::RECURRING_EDITED));
    }

    public function test_a_deleted_bill_is_recorded_as_it_was_by_then(): void
    {
        $gym = $this->gym();
        $this->whileItWaits(fn () => RecurringItem::query()->update(['name' => 'Pine Gym']));

        app(RecurringService::class)->delete($gym);

        $this->assertSame('Pine Gym', $this->was(Action::RECURRING_DELETED)['name']);
    }

    public function test_a_date_paid_meanwhile_is_not_skipped(): void
    {
        $account = $this->account();
        $gym = $this->gym($account);
        $paid = $this->typed($account, '2026-10-21', '-60', 'Pine Gym');
        $this->whileItWaits(fn () => DB::table('recurring_occurrences')->insert(['recurring_item_id' => $gym->id, 'due_date' => '2026-10-20', 'transaction_id' => $paid->id]));

        $this->assertRefused('Gym on Oct 20 is already paid.', fn () => app(RecurringService::class)->skip($gym, '2026-10-20'));
        $this->assertSame(0, $this->entries(Action::RECURRING_SKIPPED));
    }

    public function test_a_date_of_a_bill_cancelled_meanwhile_is_not_skipped(): void
    {
        $gym = $this->gym();
        $this->whileItWaits(fn () => RecurringItem::query()->update(['status' => RecurringItem::CANCELLED, 'next_date' => null]));

        $this->assertRefused("Gym isn't expected on Oct 20, 2026.", fn () => app(RecurringService::class)->skip($gym, '2026-10-20'));
    }

    public function test_undoing_a_skip_moves_back_the_next_date_the_bill_has_by_then(): void
    {
        $gym = $this->gym();
        app(RecurringService::class)->skip($gym, '2026-10-20');
        $gym->refresh();
        $this->whileItWaits(fn () => RecurringItem::query()->update(['status' => RecurringItem::CANCELLED, 'next_date' => null]));

        app(RecurringService::class)->unskip($gym, '2026-10-20');

        // Cancelled meanwhile: it has no next date to move back.
        $this->assertNull(RecurringItem::query()->sole()->next_date);
    }

    public function test_a_date_is_not_paid_by_what_paid_another_meanwhile(): void
    {
        $account = $this->account();
        [$gym, $other] = [$this->gym($account), $this->gym($account)];
        $paid = $this->typed($account, '2026-10-21', '-60', 'Pine Gym');
        $this->whileItWaits(fn () => DB::table('recurring_occurrences')->insert(['recurring_item_id' => $other->id, 'due_date' => '2026-10-20', 'transaction_id' => $paid->id]));

        $this->assertRefused('That transaction already pays another expected date.', fn () => app(RecurringService::class)->markPaid($gym, '2026-10-20', $paid));
    }

    public function test_a_date_is_not_paid_by_a_transaction_turned_round_meanwhile(): void
    {
        $account = $this->account();
        $gym = $this->gym($account);
        $paid = $this->typed($account, '2026-10-21', '-60', 'Pine Gym');
        $this->whileItWaits(fn () => DB::table('transactions')->where('id', $paid->id)->update(['amount_minor' => 6000]));

        $this->assertRefused("That transaction can't pay Gym", fn () => app(RecurringService::class)->markPaid($gym, '2026-10-20', $paid));
    }

    public function test_a_bill_moved_to_another_account_meanwhile_is_not_paid_from_the_old_one(): void
    {
        $account = $this->account();
        $gym = $this->gym($account);
        $card = $this->account('Travel Rewards Visa', AccountKind::Credit);
        $paid = $this->typed($account, '2026-10-21', '-60', 'Pine Gym');
        $this->whileItWaits(fn () => RecurringItem::query()->update(['account_id' => $card->id]));

        $this->assertRefused("That transaction can't pay Gym: choose one from Travel Rewards Visa, the same way.", fn () => app(RecurringService::class)->markPaid($gym, '2026-10-20', $paid));
    }

    // ---------------------------------------------------------------------
    // Taxes

    public function test_a_row_given_another_file_meanwhile_keeps_that_one(): void
    {
        $row = $this->expected();
        $theirs = $this->document('Theirs')->stored_file_id;
        $this->whileItWaits(fn () => TaxDocument::query()->whereKey($row->id)->update(['stored_file_id' => $theirs, 'expected' => false]));

        $this->post(route('taxes.documents.file', $row), ['file' => UploadedFile::fake()->createWithContent('letter.pdf', $this->receiptPdf('Mine'))])
            ->assertSessionHasErrors(['file' => 'Another file was added to A letter in the meantime, so this one was not. Look at that one first.']);

        // The save is undone, and the file nobody uses is gone again.
        $this->assertSame([$theirs], StoredFile::query()->pluck('id')->all());
    }

    public function test_the_same_file_added_twice_to_a_row_is_added_once(): void
    {
        $row = $this->expected();
        $file = null;
        $this->whileItWaits(function () use ($row, &$file): void {
            $file = StoredFile::query()->sole()->id;
            TaxDocument::query()->whereKey($row->id)->update(['stored_file_id' => $file, 'expected' => false]);
        });

        $saved = $this->addFile($row, 'The same');

        $this->assertSame([$file, 1], [$saved->stored_file_id, StoredFile::query()->count()]);
        $this->assertSame(0, $this->entries(Action::TAX_DOCUMENT_ADDED));
    }

    public function test_a_changed_document_records_what_it_was_by_then(): void
    {
        $document = $this->document();
        $this->whileItWaits(fn () => TaxDocument::query()->update(['title' => 'Letter from the county']));

        app(DocumentService::class)->update($document, ['tax_year' => 2026, 'title' => 'Another title', 'kind' => 'letter', 'from' => null, 'received_on' => '2026-10-02']);

        $this->assertSame(['title' => 'Letter from the county'], $this->was(Action::TAX_DOCUMENT_EDITED));
    }

    public function test_a_document_removed_meanwhile_keeps_the_day_it_was_removed(): void
    {
        $document = $this->document();
        $this->whileItWaits(fn () => TaxDocument::query()->update(['removed_at' => '2026-10-20 09:00:00']));

        app(DocumentService::class)->remove($document);

        $this->assertSame(['2026-10-20', 0], [$document->fresh()->removed_at?->format('Y-m-d'), $this->entries(Action::TAX_DOCUMENT_REMOVED)]);
    }

    public function test_a_document_brought_back_twice_is_recorded_once(): void
    {
        $document = $this->document();
        app(DocumentService::class)->remove($document);
        $this->whileItWaits(fn () => TaxDocument::query()->update(['removed_at' => null]));

        app(DocumentService::class)->restore($document);

        $this->assertSame(0, $this->entries(Action::TAX_DOCUMENT_RESTORED));
    }

    public function test_a_target_taken_away_is_recorded_as_it_was_by_then(): void
    {
        $target = $this->target();
        $this->whileItWaits(fn () => TaxTarget::query()->update(['amount_minor' => 450000]));

        app(PaymentService::class)->removeTarget($target);

        $this->assertSame(450000, $this->was(Action::TAX_TARGET_REMOVED)['amount']);
    }

    public function test_a_tag_retired_meanwhile_keeps_the_day_it_was_retired(): void
    {
        $tag = $this->medical();
        $this->whileItWaits(fn () => TaxTag::query()->whereKey($tag->id)->update(['retired_at' => '2026-10-20 09:00:00']));

        app(TagService::class)->retire($tag);

        $this->assertSame(['2026-10-20', 0], [$tag->fresh()->retired_at?->format('Y-m-d'), $this->entries(Action::TAX_TAG_RETIRED)]);
    }

    public function test_a_tag_brought_back_twice_is_recorded_once(): void
    {
        $tag = $this->medical();
        app(TagService::class)->retire($tag);
        $this->whileItWaits(fn () => TaxTag::query()->whereKey($tag->id)->update(['retired_at' => null]));

        app(TagService::class)->restore($tag);

        $this->assertSame(0, $this->entries(Action::TAX_TAG_RESTORED));
    }

    // ---------------------------------------------------------------------
    // What only the unique key stood between

    public function test_a_price_added_meanwhile_is_named_not_an_error_page(): void
    {
        $id = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock)->id;
        $this->whileItWaits(fn () => DB::table('security_prices')->insert(['security_id' => $id, 'date' => '2026-10-01', 'price' => '51', 'source' => Prices::PRICE_CSV]));

        $this->assertRefused('QRTZ already has a price on Oct 1, 2026, $51.00.', fn () => app(Prices::class)->add($id, '2026-10-01', Price::of('50')));
    }
}
