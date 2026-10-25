<?php

namespace Tests\Feature;

use App\Balances\Balances;
use App\Balances\CategoryTotal;
use App\Categories\CategoryService;
use App\History\Action;
use App\History\History;
use App\Imports\ImportService;
use App\Imports\RowStatus;
use App\Imports\StatementPreview;
use App\Models\Account;
use App\Models\Category;
use App\Models\Import;
use App\Models\Transaction;
use App\Transactions\TransactionList;
use App\Transactions\TransactionService;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\TestCase;

/**
 * The hand-worked fixture (plan: "every balance and total equals a
 * hand-worked fixture to the cent"): the Moreno household of the approved
 * mockups, built through the services, against every figure the mockups
 * show. The expected amounts are written out here as the mockups print them;
 * none of them is worked out by Keep's own code.
 */
class HouseholdFixtureTest extends TestCase
{
    use BuildsTheHousehold;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTheHousehold();
    }

    public function test_home_shows_the_mockups_balances_and_tiles(): void
    {
        $home = app(Balances::class)->home('2026-10-24');

        $this->assertSame('$25,015.48', $home->cash->format());
        $this->assertSame("\u{2212}\$1,602.97", $home->credit->format());
        $this->assertSame('$28,428.36', $home->own->format());
        $this->assertSame('$16,475.16', $home->owe->format());
        $this->assertSame('$11,953.20', $home->net->format());
        $this->assertSame(2, $home->cardsOwed);
        $this->assertSame(4, $home->needCategory);

        $groups = [];
        foreach ($home->groups as $group) {
            $groups[$group->label] = [$group->total->toPlainString(), array_map(static fn (array $r): array => [$r['account']->name, $r['balance']->toPlainString()], $group->accounts)];
        }

        $this->assertSame([
            'Checking, savings and cash' => ['25015.48', [
                ['Everyday Checking', '4218.36'],
                ['Joint Savings', '12650.00'],
                ['Emergency Fund', '8005.12'],
                ['Wallet cash', '142.00'],
            ]],
            'Credit cards' => ['-1602.97', [
                ['Travel Rewards Visa', '-1284.57'],
                ['Everyday Cash Mastercard', '-318.40'],
            ]],
            'Loans' => ['-14872.19', [['Car loan', '-14872.19']]],
            'Other' => ['3412.88', [['Health savings (HSA)', '3412.88']]],
        ], $groups);
    }

    public function test_the_accounts_page_subtotals_by_kind_and_leaves_archived_accounts_out(): void
    {
        $byKind = [];
        foreach (app(Balances::class)->byKind('2026-10-24') as $group) {
            $byKind[$group->label] = $group->total->format();
        }

        $this->assertSame([
            'Checking' => '$4,218.36',
            'Savings' => '$20,655.12',
            'Credit cards' => "\u{2212}\$1,602.97",
            'Cash' => '$142.00',
            'Loans' => "\u{2212}\$14,872.19",
            'Other' => '$3,412.88',
        ], $byKind);

        $archived = Account::query()->whereNotNull('archived_at')->orderBy('id')->get();
        $this->assertSame(['College checking', 'Fuel Rewards card'], $archived->pluck('name')->all());
        foreach ($archived as $account) {
            $this->assertSame('$0.00', app(Balances::class)->current($account)->format());
        }
    }

    public function test_every_accounts_balance_at_the_end_of_each_day_of_october(): void
    {
        // The mockups' balanceOn() for each day, in cents (October 1 to 24).
        $expected = [
            'chk' => [438054, 429411, 423956, 377738, 373804, 361298, 354192, 346562, 338037, 317425, 308279, 297742, 290623, 251676, 554758, 541658, 544018, 518660, 502783, 452068, 448393, 428094, 421836, 421836],
            'sav' => [1225000, 1225000, 1225000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000, 1265000],
            'emg' => [799408, 799408, 799408, 799408, 799408, 799408, 799408, 799408, 799408, 799408, 799408, 799408, 799408, 799408, 800512, 800512, 800512, 800512, 800512, 800512, 800512, 800512, 800512, 800512],
            'visa' => [-57491, -98751, -98751, -101499, -101499, -103341, -103341, -103640, -108052, -108052, -117047, -117047, -117632, -149432, -149432, -152702, -152702, -165335, -169935, -169935, -119935, -123253, -128457, -128457],
            'mc' => [-25176, -25176, -27386, -27386, -27386, -27386, -28816, -28816, -28816, -28816, -28816, -29665, -29665, -29665, -29665, -29665, -31290, -31290, -31290, -31290, -31290, -31290, -31840, -31840],
            'cash' => [6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 6600, 16600, 16600, 14200],
            'car' => [-1526166, -1526166, -1526166, -1526166, -1526166, -1526166, -1526166, -1526166, -1526166, -1526166, -1526166, -1526166, -1526166, -1487219, -1487219, -1487219, -1487219, -1487219, -1487219, -1487219, -1487219, -1487219, -1487219, -1487219],
            'hsa' => array_fill(0, 24, 341288),
        ];
        $balances = app(Balances::class);

        foreach ($expected as $key => $days) {
            foreach ($days as $index => $cents) {
                $day = sprintf('2026-10-%02d', $index + 1);
                $this->assertSame($cents, $balances->on($this->accounts[$key], $day)?->minor(), "{$this->accounts[$key]->name} at the end of {$day}");
            }
        }
    }

    public function test_the_balance_on_september_30_and_before_the_opening_date(): void
    {
        $balances = app(Balances::class);

        // The account page: "$3,046.32 at the end of September 30, 2026" (KM21).
        $this->assertSame('$3,046.32', $balances->on($this->accounts['chk'], '2026-09-30')->format());
        $this->assertSame("\u{2212}\$574.91", $balances->on($this->accounts['visa'], '2026-09-30')->format());
        $this->assertNull($balances->on($this->accounts['chk'], '2026-09-29'));
    }

    public function test_the_account_page_for_everyday_checking(): void
    {
        $chk = $this->accounts['chk'];
        $month = app(Balances::class)->accountMonth($chk, 2026, 10);

        // "Money in, October" and "Money out, October", transfers included.
        $this->assertSame('+$6,432.43', $month['in']->formatSigned());
        $this->assertSame("\u{2212}\$5,260.39", $month['out']->formatSigned());

        $rows = app(Balances::class)->running($chk);
        $this->assertCount(46, $rows);
        $this->assertSame('$4,218.36', $rows[0]['balance']->format());

        // The balance after the newest row of each day is that day's closing balance.
        $seen = [];
        foreach ($rows as $row) {
            $day = $row['transaction']->date->format('Y-m-d');
            if (! isset($seen[$day])) {
                $seen[$day] = true;
                $this->assertTrue(app(Balances::class)->on($chk, $day)->equals($row['balance']), "the running balance on {$day}");
            }
        }

        $last = end($rows);
        $this->assertSame('$3,046.32', $last['balance']->minus($last['transaction']->amount())->format());
    }

    public function test_spending_for_october_by_category(): void
    {
        $month = app(Balances::class)->spendingMonth(2026, 10);

        $this->assertSame('$6,424.48', $month->totalIn->format());
        $this->assertSame('$5,152.23', $month->totalOut->format());
        $this->assertSame('$1,272.25', $month->leftOver()->format());

        $lines = static fn (array $totals): array => array_map(static fn (CategoryTotal $t): array => [$t->label(), $t->amount->toPlainString()], $totals);

        $this->assertSame([
            ['Home › Rent or mortgage', '1850.00'],
            ['Food › Groceries', '777.80'],
            ['Fun › Travel', '730.60'],
            ['Home › Home improvement', '210.45'],
            ['Transportation › Fuel', '198.39'],
            ['Bills › Utilities', '176.38'],
            ['Bills › Insurance', '148.20'],
            ['Shopping › Clothing', '135.95'],
            ['Kids › Lessons', '120.00'],
            ['Food › Dining out', '118.90'],
            ['Shopping › Household', '105.40'],
            ['Bills › Phone', '95.00'],
            ['Fun › Entertainment', '86.25'],
            ['Bills › Internet', '80.00'],
            ['Needs a category', '76.25'],
            ['Health › Pharmacy', '52.67'],
            ['Transportation › Rideshare', '49.52'],
            ['Kids › School', '40.00'],
            ['Transportation › Transit', '40.00'],
            ['Fun › Subscriptions', '30.47'],
            ['Health › Doctor', '30.00'],
        ], $lines($month->out));

        $this->assertSame([
            ['Income › Paycheck', '6368.44'],
            ['Needs a category', '45.00'],
            ['Income › Interest', '11.04'],
        ], $lines($month->in));
    }

    public function test_the_refund_lowers_shopping_household_instead_of_counting_as_money_in(): void
    {
        $household = collect(app(Balances::class)->spendingMonth(2026, 10)->out)->first(fn (CategoryTotal $t): bool => $t->label() === 'Shopping › Household');

        // 27.48 + 57.92 + 38.99, less the 18.99 lamp returned to Target (KM17).
        $this->assertSame('$105.40', $household->amount->format());
    }

    public function test_spending_lists_each_transfer_once_and_finds_what_needs_a_category(): void
    {
        $list = app(TransactionList::class);

        $all = $list->find(2026, 10, limit: 100);
        $this->assertSame(66, $all['total']);
        $this->assertSame(4, $all['rows']->filter(fn (Transaction $t): bool => $t->isTransfer())->count());
        $this->assertTrue($all['rows']->filter(fn (Transaction $t): bool => $t->isTransfer())->every(fn (Transaction $t): bool => $t->amount()->isNegative()));

        // Filtered to one account, each side is its own row.
        $this->assertSame(14, $list->find(2026, 10, $this->accounts['visa']->id)['total']);
        $this->assertSame(2, $list->find(2026, 10, $this->accounts['cash']->id)['total']);

        $needs = $list->find(2026, 10, category: TransactionList::NEEDS_CATEGORY);
        $this->assertSame(4, $needs['total']);
        $this->assertEqualsCanonicalizing(
            ['VENMO CASHOUT PPD ID 5264681992', 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0423', 'PAYPAL *INSTXFER MARKETPLACE SELLER 402-935-7733 CA', 'SQ *SIGHTGLASS COFFEE SAN FRANCISCO CA'],
            $needs['rows']->pluck('payee')->all(),
        );

        // Search by name (the bank's text finds a renamed payee) and by amount.
        $this->assertSame(['Costco'], $list->find(search: 'costco whse')['rows']->pluck('payee')->all());
        $this->assertSame(['PAYPAL *INSTXFER MARKETPLACE SELLER 402-935-7733 CA'], $list->find(search: '64.00')['rows']->pluck('payee')->all());
    }

    public function test_the_october_csv_review_shows_the_mockups_counts_and_balances(): void
    {
        $preview = $this->octoberCsvPreview;
        $statement = $preview->statements[0];

        $this->assertTrue($preview->needsColumnStep());
        $this->assertStringContainsString('This file has a column, Check Number, that the file you saved columns from on October 3, 2026 didn\'t have', $preview->columnsNote);
        $this->assertSame('Found in the file: 46 of the 47 dates fit MM/DD/YYYY, and 10/23/2026 can only be read that way. The other one is listed with the rows that couldn\'t be read.', $preview->dateReason);

        $this->assertSame(47, $preview->rowCount());
        $this->assertSame(42, $statement->count(RowStatus::ADDED));
        $this->assertSame([2, 3, 4], array_map(fn ($r) => $r->line(), $statement->rowsWith(RowStatus::DUPLICATE_SKIPPED)));
        $this->assertSame(
            [[24, 'The date 10/32/2026 is not a real date.'], [38, 'Neither Debit nor Credit has an amount.']],
            array_map(fn ($r) => [$r->line(), $r->reason], $statement->rowsWith(RowStatus::UNREADABLE)),
        );

        // "Together they change Everyday Checking's balance by +$44.25, from $4,294.11 to $4,338.36."
        $this->assertSame('+$44.25', $statement->change()->formatSigned());
        $this->assertSame('$4,294.11', $statement->balanceBefore->format());
        $this->assertSame('$4,338.36', $statement->balanceAfter->format());

        // A renamed payee does not hide a duplicate (KM10).
        $paycheck = $statement->rowsWith(RowStatus::DUPLICATE_SKIPPED)[0];
        $this->assertSame('Brightline Logistics', $paycheck->duplicate->payee);
        $this->assertSame('BRIGHTLINE LOGISTICS PAYROLL PPD', $paycheck->row->bankText);

        $import = $this->imports['northfield-checking-oct-2026.csv'];
        $this->assertSame([47, 42, 3, 3, 2], [$import->row_count, $import->added_count, $import->duplicate_count, $import->skipped_count, $import->unreadable_count]);
    }

    public function test_the_october_qfx_matches_its_accounts_and_agrees_with_the_banks_balances(): void
    {
        [$card, $savings] = $this->octoberQfxPreview->statements;

        $this->assertSame('QFX (OFX 1.02)', $this->octoberQfxPreview->formatLabel);
        $this->assertSame(StatementPreview::REMEMBERED, $card->match);
        $this->assertSame('Travel Rewards Visa', $card->account->name);
        $this->assertSame("The bank says \u{2212}\$1,284.57 on Oct 23, 2026. After this import, Keep's balance on that day is \u{2212}\$1,284.57. They agree.", $card->ledger->message);

        // The savings account is new to Keep: a match is suggested (KM11).
        $this->assertSame(StatementPreview::UNMATCHED, $savings->match);
        $this->assertSame('Emergency Fund', $savings->suggestion->name);
        $this->assertSame('Suggested: Emergency Fund is at Lakeshore Bank and also ends in 1186.', $savings->suggestionReason);
        $this->assertFalse($this->octoberQfxPreview->canImport());

        $import = $this->imports['lakeshore-oct-2026.qfx'];
        $this->assertSame([20, 15, 5], [$import->row_count, $import->added_count, $import->before_opening_count]);
        $this->assertSame($this->accounts['emg']->id, Account::query()->whereHas('ofxIds')->where('name', 'Emergency Fund')->value('id'));
    }

    public function test_deleting_costco_shows_the_balance_before_and_after(): void
    {
        $costco = Transaction::query()->where('payee', 'Costco')->firstOrFail();
        $preview = app(TransactionService::class)->deletePreview($costco);

        $this->assertSame('$4,218.36', $preview['balance_before']->format());
        $this->assertSame('$4,431.94', $preview['balance_after']->format());
        $this->assertTrue($preview['imported']);
    }

    public function test_costcos_history_lists_every_change_newest_first(): void
    {
        $costco = Transaction::query()->where('payee', 'Costco')->firstOrFail();
        $history = History::of('transaction', $costco->id);

        $this->assertSame([
            [Action::TRANSACTION_EDITED, '2026-10-24 10:12', ['memo' => 'Groceries and a new kettle']],
            [Action::TRANSACTION_EDITED, '2026-10-24 10:09', ['payee' => 'Costco']],
            [Action::TRANSACTION_EDITED, '2026-10-24 10:02', ['category_id' => $this->category('Food › Groceries')->id, 'category' => 'Food › Groceries']],
            [Action::TRANSACTION_IMPORTED, '2026-10-24 09:41', null],
        ], $history->map(fn ($e) => [$e->action, $e->happened_at->format('Y-m-d H:i'), $e->action === Action::TRANSACTION_IMPORTED ? null : $e->new_values])->all());

        $this->assertSame(['payee' => 'COSTCO WHSE #0123 SAN LEANDRO CA'], $history[1]->old_values);
        $this->assertSame(35, $history[3]->new_values['import_line']);
        $this->assertSame('northfield-checking-oct-2026.csv', $history[3]->new_values['file_name']);

        // The groceries were given their category together, in one batch.
        $this->assertSame(7, History::batchSize($history[2]->batch));
    }

    public function test_undoing_the_october_csv_import(): void
    {
        $imports = app(ImportService::class);
        $import = $this->imports['northfield-checking-oct-2026.csv'];
        $summary = $imports->undoPreview($import);

        $this->assertSame(42, $summary->transactionCount);
        $this->assertSame(35, $summary->categorized);
        $this->assertSame(2, $summary->renamed);
        $this->assertSame(4, $summary->transfers);
        $this->assertSame(['Joint Savings', 'Car loan', 'Wallet cash'], array_map(fn (Transaction $t) => $t->account->name, $summary->otherSidesRemoved));
        $this->assertSame(['Travel Rewards Visa'], array_map(fn (Transaction $t) => $t->account->name, $summary->otherSidesUnlinked));

        $chk = $summary->balanceOf($this->accounts['chk']);
        $this->assertSame(['$4,218.36', '$4,174.11'], [$chk['before']->format(), $chk['after']->format()]);

        $this->at('2026-10-24 13:00');
        $imports->undo($import);

        $balances = app(Balances::class);
        $this->assertSame('$4,174.11', $balances->current($this->accounts['chk'])->format());
        $this->assertSame('$12,250.00', $balances->current($this->accounts['sav'])->format());
        $this->assertSame("\u{2212}\$15,261.66", $balances->current($this->accounts['car'])->format());
        $this->assertSame('$42.00', $balances->current($this->accounts['cash'])->format());
        $this->assertSame("\u{2212}\$1,284.57", $balances->current($this->accounts['visa'])->format());

        // The card's payment stays, unlinked, and now needs a category; the
        // check typed by hand is untouched.
        $payment = $this->transaction('visa', '2026-10-21', 'PAYMENT THANK YOU', 50000);
        $this->assertFalse($payment->isTransfer());
        $this->assertSame(2, $balances->needCategory());
        $this->assertTrue(Transaction::query()->where('payee', 'Riverside Piano Studio')->exists());

        $import->refresh();
        $this->assertTrue($import->isUndone());
        $this->assertSame(42, $import->removed_count);
        $this->assertSame(Action::IMPORT_UNDONE, History::of('import', $import->id)->first()->action);
    }

    public function test_the_retired_category_stays_and_cannot_be_chosen(): void
    {
        $video = Category::query()->where('name', 'Video rentals')->firstOrFail();

        $this->assertTrue($video->isRetired());
        $this->assertSame('2026-08-02', $video->retired_at->format('Y-m-d'));
        $this->assertFalse(app(CategoryService::class)->choosable()->contains('id', $video->id));
    }

    public function test_the_imports_history_counts(): void
    {
        $rows = Import::query()->orderBy('imported_at')->get()->map(fn (Import $i) => [$i->file_name, $i->added_count, $i->skipped_count, $i->already_count, $i->unreadable_count, $i->before_opening_count])->all();

        $this->assertSame([
            ['lakeshore-sep-2026.qfx', 0, 0, 0, 0, 4],
            ['northfield-checking-sep-2026.csv', 3, 0, 0, 0, 5],
            ['pinecrest-activity-2026-10-23.csv', 5, 0, 0, 0, 0],
            ['lakeshore-oct-2026.qfx', 15, 0, 0, 0, 5],
            ['northfield-checking-oct-2026.csv', 42, 3, 0, 2, 0],
        ], $rows);
    }
}
