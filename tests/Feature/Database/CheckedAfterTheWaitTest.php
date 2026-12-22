<?php

namespace Tests\Feature\Database;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Attachments\AttachmentService;
use App\Categories\CategoryService;
use App\Invest\ActivityService;
use App\Invest\Prices;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\CategoryGroup;
use App\Models\DebtPlan;
use App\Models\Goal;
use App\Models\HistoryEntry;
use App\Models\Import;
use App\Models\Reconciliation;
use App\Models\Rule;
use App\Models\Security;
use App\Models\TaxTag;
use App\Models\Transaction;
use App\Money\Money;
use App\Money\Price;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\Debt\InterestMethod;
use App\Plan\Debt\MinimumRule;
use App\Plan\Debt\Planner;
use App\Plan\Debt\Terms;
use App\Plan\Goals\GoalService;
use App\Reconcile\ReconciliationService;
use App\Rules\RuleService;
use App\Support\KeepException;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.6: what a save is refused for, or asks about, is looked at once it
 * is its turn (App\Support\Saving), not only when its page was opened.
 *
 * Another save finishing while this one waits is played here in one process:
 * whileItWaits() makes the other's change at the moment the save begins,
 * after everything the save read before it and before anything it reads
 * inside. Two real connections are TwoWritersTest's, on a server.
 */
class CheckedAfterTheWaitTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
    }

    /** What another save does while the next one waits for its turn. */
    private function whileItWaits(Closure $other): void
    {
        // The first page anyone opens adds these, in a transaction of its own; not this one.
        app(CategoryService::class)->installStarterSet();

        $done = false;
        Event::listen(TransactionBeginning::class, static function (TransactionBeginning $event) use ($other, &$done): void {
            if (! $done && $event->connection->transactionLevel() === 1) {
                $done = true;
                $other();
            }
        });
    }

    /** The same, for a page that makes its change once as a preview and undoes it before it saves. */
    private function afterThePreview(Closure $other): void
    {
        $done = false;
        Event::listen(TransactionRolledBack::class, static function (TransactionRolledBack $event) use ($other, &$done): void {
            if (! $done && $event->connection->transactionLevel() === 0) {
                $done = true;
                $other();
            }
        });
    }

    /** @param  Closure(): mixed  $save */
    private function assertRefused(string $words, Closure $save): void
    {
        try {
            $save();
        } catch (KeepException $e) {
            $this->assertStringContainsString($words, $e->getMessage());
            $this->assertSame(0, DB::transactionLevel());

            return;
        }

        $this->fail('It went through.');
    }

    private function brokerage(): Account
    {
        return $this->account('Harborview Brokerage', AccountKind::Brokerage, '10000.00', '2025-10-31');
    }

    private function security(string $symbol = 'QRTZ', string $name = 'Quartzline Systems'): Security
    {
        return app(Securities::class)->add($symbol, $name, SecurityType::Stock);
    }

    private function terms(): Terms
    {
        return new Terms(22990, InterestMethod::Daily, MinimumRule::Fixed, minimumAmount: Money::of('40'), dueDay: 21);
    }

    /** A card with $900.00 owed and its terms typed. */
    private function card(string $name = 'Travel Rewards Visa'): Account
    {
        $card = $this->account($name, AccountKind::Credit, '-900.00', '2026-09-30');
        app(Planner::class)->saveTerms($card, $this->terms());

        return $card;
    }

    /** A finished statement with this account's transactions on it. */
    private function finishStatement(Account $account, string $closing): Reconciliation
    {
        $service = app(ReconciliationService::class);
        $statement = $service->start($account, '2026-09-30', Money::of($closing));
        $service->saveTicks($statement, Transaction::query()->where('account_id', $account->id)->pluck('id')->map(fn ($id): int => (int) $id)->all());

        return $service->finish($statement);
    }

    // ---------------------------------------------------------------------
    // The turn itself

    /** @return array<string, array{0: Closure(self): Closure}> each save, prepared and given back to run */
    public static function savesThatTakeATurn(): array
    {
        return [
            'renaming a category' => [static function (self $t): Closure {
                $category = $t->starter('Food › Groceries');

                return fn () => app(CategoryService::class)->rename($category, 'Food shop');
            }],
            'moving a category' => [static function (self $t): Closure {
                $category = $t->starter('Food › Groceries');
                $group = CategoryGroup::query()->where('kind', $category->group->kind)->whereKeyNot($category->category_group_id)->firstOrFail();

                return fn () => app(CategoryService::class)->move($category, $group);
            }],
            'retiring a category' => [static function (self $t): Closure {
                $category = $t->starter('Food › Groceries');

                return fn () => app(CategoryService::class)->retire($category);
            }],
            'bringing a category back' => [static function (self $t): Closure {
                $category = app(CategoryService::class)->retire($t->starter('Food › Groceries'));

                return fn () => app(CategoryService::class)->restore($category);
            }],
            'a category\'s suggested tag' => [static function (self $t): Closure {
                $category = $t->starter('Food › Groceries');
                $tag = app(TagService::class)->add('Medical', TagPurpose::Medical);

                return fn () => app(TagService::class)->suggest($category, $tag);
            }],
            'turning a rule off' => [static function (self $t): Closure {
                $rule = $t->rule();

                return fn () => app(RuleService::class)->setEnabled($rule, false);
            }],
            'changing a price' => [static function (self $t): Closure {
                $id = app(Prices::class)->add($t->security()->id, '2026-10-01', Price::of('50'));

                return fn () => app(Prices::class)->change($id, '2026-10-01', Price::of('51'));
            }],
            'removing a price' => [static function (self $t): Closure {
                $id = app(Prices::class)->add($t->security()->id, '2026-10-01', Price::of('50'));

                return fn () => app(Prices::class)->remove($id);
            }],
            'retiring a security' => [static function (self $t): Closure {
                $security = $t->security();

                return fn () => app(Securities::class)->retire($security);
            }],
            'bringing a security back' => [static function (self $t): Closure {
                $security = app(Securities::class)->retire($t->security());

                return fn () => app(Securities::class)->unretire($security);
            }],
            'deleting a security' => [static function (self $t): Closure {
                $security = $t->security();

                return fn () => app(Securities::class)->delete($security);
            }],
            'removing an attached file' => [static function (self $t): Closure {
                $attachment = $t->attachment();

                return fn () => app(AttachmentService::class)->remove($attachment);
            }],
        ];
    }

    private function rule(): Rule
    {
        return app(RuleService::class)->add(['match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'CORNER CAFE', 'set_category_id' => $this->starter('Food › Groceries')->id]);
    }

    private function attachment(): Attachment
    {
        $transaction = $this->typed($this->account(), '2026-02-03', '-8.40', 'Corner cafe');

        return Attachment::query()->create(['transaction_id' => $transaction->id, 'original_name' => 'receipt.pdf', 'media_type' => 'application/pdf', 'size_bytes' => 10, 'sha256' => str_repeat('a', 64)]);
    }

    /**
     * The first thing such a save asks the database is for its turn. SQLite
     * needs none, so there the connection is called a MySQL one for this
     * test: Saving then sends the same statement (without the "for update"
     * that SQLite has no words for), which is enough to see that it is first.
     */
    #[DataProvider('savesThatTakeATurn')]
    public function test_a_small_save_takes_its_turn_before_it_reads_anything(Closure $prepare): void
    {
        $save = $prepare($this);
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = str_replace('`', '"', strtolower($query->sql));
        });

        if ($this->engine() === 'sqlite') {
            (function (): void {
                $this->config['driver'] = 'mysql';
            })->call(DB::connection());
        }

        $save();

        $this->assertStringStartsWith('select "id" from "users" order by "id" asc limit 1', $statements[0]);
        $this->assertGreaterThan(2, count($statements), 'and then it does what it is for');
    }

    // ---------------------------------------------------------------------
    // What the small saves check and write, after the wait

    public function test_a_category_is_not_given_a_name_taken_meanwhile(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $this->whileItWaits(fn () => app(CategoryService::class)->add($groceries->group, 'Food shop'));

        $this->assertRefused('Food already has a category called Food shop.', fn () => app(CategoryService::class)->rename($groceries, 'Food shop'));
        $this->assertSame('Groceries', $groceries->fresh()->name);
    }

    public function test_a_category_is_not_moved_beside_one_of_its_name_added_meanwhile(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $group = CategoryGroup::query()->where('kind', $groceries->group->kind)->whereKeyNot($groceries->category_group_id)->firstOrFail();
        $this->whileItWaits(fn () => app(CategoryService::class)->add($group, 'Groceries'));

        $this->assertRefused('already has a category called Groceries.', fn () => app(CategoryService::class)->move($groceries, $group));
        $this->assertSame($groceries->category_group_id, $groceries->fresh()->category_group_id);
    }

    public function test_a_renamed_category_records_the_name_it_had_by_then(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $this->whileItWaits(fn () => DB::table('categories')->where('id', $groceries->id)->update(['name' => 'Food at home']));

        app(CategoryService::class)->rename($groceries, 'Food shop');

        $this->assertSame(['name' => 'Food at home'], HistoryEntry::query()->where('subject_type', 'category')->where('subject_id', $groceries->id)->latest('id')->firstOrFail()->old_values);
    }

    public function test_what_the_other_save_did_already_is_not_done_or_recorded_twice(): void
    {
        $count = static fn (): int => DB::table('activity_history')->count();
        $at = '2026-10-01 08:00:00';

        $category = $this->starter('Food › Groceries');
        $before = $count();
        $this->whileItWaits(fn () => DB::table('categories')->where('id', $category->id)->update(['retired_at' => $at]));
        app(CategoryService::class)->retire($category);
        $this->assertSame([$before, $at], [$count(), $category->fresh()->retired_at->format('Y-m-d H:i:s')]);

        $this->whileItWaits(fn () => DB::table('categories')->where('id', $category->id)->update(['retired_at' => null]));
        app(CategoryService::class)->restore($category);
        $this->assertSame($before, $count());

        $rule = $this->rule();
        $before = $count();
        $this->whileItWaits(fn () => DB::table('rules')->where('id', $rule->id)->update(['enabled' => false]));
        app(RuleService::class)->setEnabled($rule, false);
        $this->assertSame($before, $count());

        $security = $this->security();
        $before = $count();
        $this->whileItWaits(fn () => DB::table('securities')->where('id', $security->id)->update(['retired_at' => $at]));
        app(Securities::class)->retire($security);
        $this->assertSame([$before, $at], [$count(), $security->fresh()->retired_at->format('Y-m-d H:i:s')]);

        $this->whileItWaits(fn () => DB::table('securities')->where('id', $security->id)->update(['retired_at' => null]));
        app(Securities::class)->unretire($security);
        $this->assertSame($before, $count());
    }

    public function test_a_tag_retired_meanwhile_is_not_suggested(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $tag = app(TagService::class)->add('Medical', TagPurpose::Medical);
        $this->whileItWaits(fn () => DB::table('tax_tags')->where('id', $tag->id)->update(['retired_at' => '2026-10-01 08:00:00']));

        $this->assertRefused('Medical is retired', fn () => app(TagService::class)->suggest($groceries, TaxTag::query()->findOrFail($tag->id)));
        $this->assertNull($groceries->fresh()->suggested_tax_tag_id);
    }

    public function test_a_price_is_changed_and_removed_as_it_is_by_then(): void
    {
        $prices = app(Prices::class);
        $qrtz = $this->security();
        $id = $prices->add($qrtz->id, '2026-10-01', Price::of('50'));

        $this->whileItWaits(fn () => $prices->add($qrtz->id, '2026-10-02', Price::of('52')));
        $this->assertRefused('QRTZ already has a price on Oct 2, 2026', fn () => $prices->change($id, '2026-10-02', Price::of('51')));

        $this->whileItWaits(fn () => DB::table('security_prices')->where('id', $id)->delete());
        $this->assertRefused('That price is no longer there.', fn () => $prices->remove($id));

        $this->whileItWaits(fn () => DB::table('security_prices')->where('id', $id)->update(['price' => '53.000000000000']));
        $prices->change($id, '2026-10-01', Price::of('51'));
        $this->assertStringStartsWith('53', HistoryEntry::query()->where('subject_type', 'security')->latest('id')->firstOrFail()->old_values['price']);
    }

    public function test_a_security_given_a_price_or_activity_meanwhile_is_not_deleted(): void
    {
        $qrtz = $this->security();
        $brokerage = $this->brokerage();

        $this->whileItWaits(fn () => app(Prices::class)->add($qrtz->id, '2026-10-01', Price::of('50')));
        $this->assertRefused("QRTZ has prices, so it can't be deleted.", fn () => app(Securities::class)->delete($qrtz));

        $this->whileItWaits(fn () => app(ActivityService::class)->add(['account_id' => $brokerage->id, 'kind' => 'dividend', 'date' => '2026-09-15', 'security_id' => $qrtz->id, 'amount_minor' => 369]));
        $this->assertRefused('QRTZ is named by 1 investment activity', fn () => app(Securities::class)->delete($qrtz));

        $this->assertNotNull($qrtz->fresh());
    }

    // ---------------------------------------------------------------------
    // Accounts

    /** @return array<string, array{0: AccountKind, 1: Closure(self, Account): mixed, 2: string}> */
    public static function whatAnAccountIsGiven(): array
    {
        return [
            'a transaction' => [AccountKind::Checking, static fn (self $t, Account $a) => $t->typed($a, '2026-10-03', '-5', 'Coffee'), 'New one holds 1 transaction, so it can\'t be deleted.'],
            'investment activity' => [AccountKind::Brokerage, static fn (self $t, Account $a) => app(ActivityService::class)->add(['account_id' => $a->id, 'kind' => 'opening', 'date' => '2026-09-30', 'acquired_on' => '2025-01-10', 'security_id' => $t->security()->id, 'quantity' => '10', 'basis_minor' => 50000]), 'New one holds 1 investment activity, so it can\'t be deleted.'],
            'a place in a debt plan' => [AccountKind::Credit, static function (self $t, Account $a): void {
                app(Planner::class)->saveTerms($a, $t->terms());
                $planner = app(Planner::class);
                $planner->keep($planner->draft([], '2026-10-24'));
            }, 'New one is in a debt plan (Snowball from October 24, 2026), so it can\'t be deleted.'],
            'a goal\'s money' => [AccountKind::Savings, static fn (self $t, Account $a) => app(GoalService::class)->add(['name' => 'San Diego trip', 'target' => Money::of('1500'), 'money' => Goal::EARMARK, 'account_id' => $a->id]), 'New one holds the money of a goal (San Diego trip), so it can\'t be deleted.'],
            'a one-time item' => [AccountKind::Checking, static fn (self $t, Account $a) => app(PlannedItems::class)->add(['date' => '2026-11-18', 'account_id' => $a->id, 'amount' => Money::of('-212'), 'name' => 'Car registration']), 'New one has a one-time expected item (Car registration, Nov 18, 2026), so it can\'t be deleted.'],
        ];
    }

    #[DataProvider('whatAnAccountIsGiven')]
    public function test_an_account_given_something_meanwhile_is_not_deleted_and_says_why(AccountKind $kind, Closure $give, string $words): void
    {
        $account = $this->account('New one', $kind, $kind === AccountKind::Credit ? '-900.00' : '0', '2026-09-30');
        $this->whileItWaits(fn () => $give($this, $account));

        $this->from(route('accounts.edit', $account))->delete(route('accounts.destroy', $account))
            ->assertRedirect(route('accounts.edit', $account))->assertSessionHasErrors('form');

        $this->assertStringContainsString($words, (string) session('errors')->first('form'));
        $this->assertNotNull($account->fresh());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_an_account_is_changed_against_what_is_there_by_then(): void
    {
        $service = app(AccountService::class);
        $checking = $this->account('Everyday', AccountKind::Checking, '0', '2026-09-30');
        $brokerage = $this->brokerage();
        $qrtz = $this->security();

        $this->whileItWaits(fn () => $this->account('Joint'));
        $this->assertRefused('You already have an account called Joint.', fn () => $service->update($checking, ['name' => 'Joint']));

        $this->whileItWaits(fn () => $this->typed($checking, '2026-10-02', '-5', 'Coffee'));
        $this->assertRefused('1 transaction is on or before October 5, 2026.', fn () => $service->update($checking, ['opening_date' => '2026-10-05']));

        $this->whileItWaits(fn () => app(ActivityService::class)->add(['account_id' => $brokerage->id, 'kind' => 'dividend', 'date' => '2026-09-15', 'security_id' => $qrtz->id, 'amount_minor' => 369]));
        $this->assertRefused('Harborview Brokerage holds 1 investment activity', fn () => $service->update($brokerage, ['kind' => AccountKind::Savings]));

        // And what it says it was is what the other save left.
        $this->whileItWaits(fn () => DB::table('accounts')->where('id', $checking->id)->update(['name' => 'Household']));
        $service->update($checking, ['name' => 'Joint']);
        $this->assertSame(['name' => 'Household'], HistoryEntry::query()->where('subject_type', 'account')->latest('id')->firstOrFail()->old_values);
    }

    public function test_an_account_is_archived_against_its_balance_and_last_transaction_by_then(): void
    {
        $service = app(AccountService::class);
        $checking = $this->account('Everyday', AccountKind::Checking, '0', '2026-09-30');

        $this->whileItWaits(fn () => $this->typed($checking, '2026-10-20', '25', 'Refund'));
        $this->assertRefused('It still has a balance. Its balance is $25.00.', fn () => $service->archive($checking));

        $this->whileItWaits(fn () => $this->typed($checking, '2026-10-20', '25', 'Refund'));
        $this->assertRefused('Enter a day on or after October 20, 2026, its last transaction.', fn () => $service->archive($checking, '2026-10-10'));
        $this->assertFalse($checking->fresh()->isArchived());

        // Archived, or brought back, by the other save: left as it did it.
        $entries = DB::table('activity_history')->count();
        $this->whileItWaits(fn () => DB::table('accounts')->where('id', $checking->id)->update(['archived_at' => '2026-10-01 08:00:00']));
        $service->archive($checking);
        $this->assertSame('2026-10-01 08:00:00', $checking->fresh()->archived_at->format('Y-m-d H:i:s'));

        $this->whileItWaits(fn () => DB::table('accounts')->where('id', $checking->id)->update(['archived_at' => null]));
        $service->restore($checking);
        $this->assertSame($entries, DB::table('activity_history')->count());
    }

    // ---------------------------------------------------------------------
    // "This is reconciled"

    public function test_a_transaction_reconciled_meanwhile_asks_before_it_changes(): void
    {
        $checking = $this->account();
        $shop = $this->typed($checking, '2026-09-18', '-23.53', 'Grocer');
        $form = ['account' => $checking->id, 'date' => '2026-09-18', 'direction' => 'out', 'amount' => '32.53', 'payee' => 'Grocer', 'category' => '', 'memo' => ''];
        $this->whileItWaits(fn () => $this->finishStatement($checking, '-23.53'));

        $this->put(route('transactions.update', $shop), $form)->assertRedirect(route('transactions.edit', $shop))->assertSessionHas('reconciled_ask', true);

        $this->assertSame(-2353, $shop->fresh()->amount_minor);
        $this->assertNull(Reconciliation::query()->sole()->changed_at);
        $this->get(route('transactions.edit', $shop))->assertSee('This transaction is reconciled.')->assertSee('Change it anyway')->assertSee('value="32.53"', false);

        $this->put(route('transactions.update', $shop), ['reconciled_ok' => '1'] + $form)->assertSessionHas('status', 'Saved the changes.');
        $this->assertSame(-3253, $shop->fresh()->amount_minor);
    }

    public function test_a_transaction_reconciled_meanwhile_asks_before_it_is_deleted(): void
    {
        $checking = $this->account();
        $shop = $this->typed($checking, '2026-09-18', '-23.53', 'Grocer');
        $this->whileItWaits(fn () => $this->finishStatement($checking, '-23.53'));

        $this->delete(route('transactions.destroy', $shop))->assertRedirect(route('transactions.delete', $shop));

        $this->assertNotNull($shop->fresh());
        $this->assertNull(Reconciliation::query()->sole()->changed_at);
    }

    /** @return array{0: Account, 1: Transaction, 2: array<string, mixed>} a split transaction, and its form with a new amount and date */
    private function splitWithANewAmount(): array
    {
        $checking = $this->account();
        $groceries = $this->starter('Food › Groceries');
        $shop = $this->typed($checking, '2026-09-18', '-30.00', 'Grocer');
        app(SplitService::class)->split($shop, [new SplitLine($groceries->id, Money::of('-20.00')), new SplitLine(null, Money::of('-10.00'))]);

        return [$checking, $shop, [
            'account' => $checking->id, 'date' => '2026-09-19', 'direction' => 'out', 'amount' => '36.00', 'payee' => 'Grocer', 'memo' => '',
            'lines' => [['category' => $groceries->id, 'amount' => '20.00', 'memo' => ''], ['category' => '', 'amount' => '10.00', 'memo' => '']],
        ]];
    }

    public function test_a_split_transaction_reconciled_meanwhile_asks_before_its_date_changes(): void
    {
        [$checking, $shop, $form] = $this->splitWithANewAmount();
        $this->whileItWaits(fn () => $this->finishStatement($checking, '-30.00'));

        $this->put(route('transactions.update', $shop), $form)->assertRedirect(route('transactions.edit', $shop))->assertSessionHas('reconciled_ask', true);

        $this->assertSame('2026-09-18', $shop->fresh()->date->format('Y-m-d'));
    }

    public function test_a_split_transaction_reconciled_before_its_lines_are_rebalanced_asks_once(): void
    {
        [$checking, $shop, $form] = $this->splitWithANewAmount();
        $amount = ['amount' => '36.00', 'direction' => 'out'];
        $rebalance = $amount + ['rebalance' => 'line-0'];

        // Not reconciled yet: straight to where the difference goes.
        $this->put(route('transactions.update', $shop), $form)->assertRedirect(route('transactions.rebalance', [$shop] + $amount));
        $this->get(route('transactions.rebalance', [$shop] + $amount))->assertOk()->assertDontSee('reconciled_ok');

        // Its statement is finished while that page is open.
        $this->finishStatement($checking, '-30.00');
        $this->post(route('transactions.rebalance.store', $shop), $rebalance)->assertRedirect(route('transactions.edit', $shop))->assertSessionHas('reconciled_ask', true);
        $this->assertSame(-3000, $shop->fresh()->amount_minor);
        $this->get(route('transactions.edit', $shop))->assertSee('This transaction is reconciled.')->assertSee('value="36.00"', false)->assertSee('value="20.00"', false);

        // "Change it anyway" is carried to the next page, which doesn't ask a second time.
        $this->put(route('transactions.update', $shop), ['reconciled_ok' => '1'] + $form)->assertRedirect(route('transactions.rebalance', [$shop] + $amount + ['reconciled_ok' => 1]));
        $this->get(route('transactions.rebalance', [$shop] + $amount + ['reconciled_ok' => 1]))->assertOk()->assertSee('<input type="hidden" name="reconciled_ok" value="1">', false);
        $this->post(route('transactions.rebalance.store', $shop), $rebalance + ['reconciled_ok' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([-3600, -3600], [$shop->fresh()->amount_minor, (int) DB::table('transaction_splits')->where('transaction_id', $shop->id)->sum('amount_minor')]);
    }

    /** @return array{0: Account, 1: int, 2: Transaction, 3: array<string, mixed>} a dividend, its cash, and its form with another amount */
    private function dividend(): array
    {
        $brokerage = $this->brokerage();
        $qrtz = $this->security();
        $id = app(ActivityService::class)->add(['account_id' => $brokerage->id, 'kind' => 'dividend', 'date' => '2026-09-15', 'security_id' => $qrtz->id, 'amount_minor' => 369]);

        return [$brokerage, $id, Transaction::query()->where('account_id', $brokerage->id)->sole(), ['account' => $brokerage->id, 'date' => '2026-09-15', 'security' => $qrtz->id, 'amount' => '3.96', 'action' => 'save']];
    }

    public function test_an_activity_whose_cash_was_reconciled_meanwhile_asks_before_it_changes(): void
    {
        [$brokerage, $id, $cash, $form] = $this->dividend();
        $this->afterThePreview(fn () => $this->finishStatement($brokerage, '10003.69'));

        $this->put(route('plan.investments.activity.update', $id), $form)->assertRedirect(route('plan.investments.activity.edit', $id))->assertSessionHas('reconciled_ask');

        $this->assertSame(369, $cash->fresh()->amount_minor);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertNull(Reconciliation::query()->sole()->changed_at);
        $this->get(route('plan.investments.activity.edit', $id))->assertSee('Its cash is reconciled.')->assertSee('Change it anyway');

        $this->put(route('plan.investments.activity.update', $id), ['reconciled_ok' => '1'] + $form)->assertSessionHasNoErrors();
        $this->assertSame(396, $cash->fresh()->amount_minor);
        $this->assertNotNull(Reconciliation::query()->sole()->changed_at);
    }

    public function test_an_activity_whose_cash_was_reconciled_meanwhile_asks_before_it_is_removed(): void
    {
        [$brokerage, $id] = $this->dividend();
        $this->whileItWaits(fn () => $this->finishStatement($brokerage, '10003.69'));

        $this->delete(route('plan.investments.activity.destroy', $id))->assertRedirect(route('plan.investments.activity.delete', $id));

        $this->assertTrue(DB::table('investment_activities')->where('id', $id)->exists());
    }

    // ---------------------------------------------------------------------
    // An activity file, and a debt plan

    /** An activity file with a purchase and a dividend, read and mapped: its token. */
    private function waitingFile(Account $brokerage): string
    {
        $csv = "Date,Action,Symbol,Quantity,Amount\n2026-05-01,Buy,QRTZ,5,-300.00\n2026-06-15,Dividend,QRTZ,,4.10\n";
        $upload = $this->post(route('plan.investments.activity.import.upload'), ['account' => $brokerage->id, 'file' => UploadedFile::fake()->createWithContent('activity.csv', $csv)]);
        preg_match('~/import/([0-9a-f]{32})/~', (string) $upload->headers->get('Location'), $m);
        $this->post(route('plan.investments.activity.import.map.store', $m[1]), [
            'col_date' => 'Date', 'col_action' => 'Action', 'col_symbol' => 'Symbol', 'col_quantity' => 'Quantity', 'col_amount' => 'Amount',
            'format' => 'YYYY-MM-DD', 'decimal' => '.', 'sign' => 'minus', 'action' => ['buy', 'dividend'], 'remember' => '1',
        ])->assertSessionHasNoErrors();

        return $m[1];
    }

    public function test_rows_added_meanwhile_are_left_out_of_an_activity_file(): void
    {
        $brokerage = $this->brokerage();
        $qrtz = $this->security();
        $token = $this->waitingFile($brokerage);
        $dividend = ['account_id' => $brokerage->id, 'kind' => 'dividend', 'date' => '2026-06-15', 'security_id' => $qrtz->id, 'amount_minor' => 410];
        $this->whileItWaits(fn () => app(ActivityService::class)->add($dividend));

        $this->post(route('plan.investments.activity.import.commit', $token))->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'From activity.csv: imported 1 activity into Harborview Brokerage.')
            ->assertSessionHas('status_detail', '1 row left out.');

        $this->assertSame(['buy' => 1, 'dividend' => 1], DB::table('investment_activities')->selectRaw('kind, count(*) as n')->groupBy('kind')->orderBy('kind')->pluck('n', 'kind')->map(fn ($n): int => (int) $n)->all());
        $import = Import::query()->activityFiles()->sole();
        $this->assertSame([2, 1, 1], [$import->row_count, $import->added_count, $import->already_count]);
    }

    public function test_an_activity_file_all_added_meanwhile_adds_nothing(): void
    {
        $brokerage = $this->brokerage();
        $qrtz = $this->security();
        $token = $this->waitingFile($brokerage);
        $this->whileItWaits(fn () => app(ActivityService::class)->addMany([
            ['fields' => ['account_id' => $brokerage->id, 'kind' => 'buy', 'date' => '2026-05-01', 'security_id' => $qrtz->id, 'quantity' => '5', 'amount_minor' => 30000]],
            ['fields' => ['account_id' => $brokerage->id, 'kind' => 'dividend', 'date' => '2026-06-15', 'security_id' => $qrtz->id, 'amount_minor' => 410]],
        ]));

        $this->post(route('plan.investments.activity.import.commit', $token))->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Read activity.csv: nothing to import into Harborview Brokerage.');

        $this->assertSame([2, 0], [DB::table('investment_activities')->count(), Import::query()->activityFiles()->count()]);
    }

    public function test_a_debt_plan_starts_from_what_is_owed_by_then(): void
    {
        $visa = $this->card();
        $planner = app(Planner::class);
        $draft = $planner->draft([], '2026-10-24');
        $this->assertSame('900.00', $draft->chosen()?->debts[0]->owed->toPlainString());
        $this->whileItWaits(fn () => $this->typed($visa, '2026-10-20', '250.00', 'Payment'));

        $plan = $planner->keep($draft);

        $this->assertSame(65000, (int) $plan->debts()->sole()->start_balance_minor);
    }

    public function test_a_debt_plan_whose_debts_were_paid_meanwhile_is_not_kept(): void
    {
        $visa = $this->card();
        $planner = app(Planner::class);
        $draft = $planner->draft(['shown' => 1, 'debts' => [$visa->id], 'starts_on' => '2026-10-24'], '2026-10-24');
        $this->assertTrue($draft->canKeep());
        $this->whileItWaits(fn () => $this->typed($visa, '2026-10-20', '900.00', 'Payment'));

        $this->assertRefused('There is no debt in this plan to keep.', fn () => $planner->keep($draft));
        $this->assertSame(0, DebtPlan::query()->count());
    }

    public function test_terms_are_not_saved_for_an_account_made_another_kind_meanwhile(): void
    {
        $visa = $this->account('Travel Rewards Visa', AccountKind::Credit, '-900.00', '2026-09-30');
        $this->whileItWaits(fn () => DB::table('accounts')->where('id', $visa->id)->update(['kind' => AccountKind::Savings->value]));

        $this->assertRefused('Terms are for a loan or a credit card.', fn () => app(Planner::class)->saveTerms($visa, $this->terms()));
        $this->assertSame(0, DB::table('debt_terms')->count());
    }
}
