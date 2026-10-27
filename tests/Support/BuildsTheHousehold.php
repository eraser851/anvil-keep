<?php

namespace Tests\Support;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Categories\CategoryService;
use App\Imports\ImportPreview;
use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Import;
use App\Models\Transaction;
use App\Money\AmountEntry;
use App\Money\Money;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Builds the Moreno household of the approved mockups through Keep's own
 * services, the way a person would: accounts opened at their September 30
 * balances, four statement files imported (with their duplicates, unreadable
 * rows and rows before the opening date), categories set one at a time and
 * in bulk, payees renamed, four transfers marked, and two transactions typed
 * by hand. The clock is set to the mockups' times at each step.
 *
 * The mockups' data file holds October's rows and each account's balance
 * today, so the fixture opens each account at the end of September 30 with
 * the balance the mockups work out for that day (the new-account form's
 * default date); the January-to-September history the mockups summarize is
 * not in it.
 */
trait BuildsTheHousehold
{
    /** @var array<string, Account> by the mockups' key: chk, sav, emg, visa, mc, cash, car, hsa */
    protected array $accounts = [];

    /** @var array<string, Import> by file name */
    protected array $imports = [];

    /** The review of the October CSV file, as it was shown before importing. */
    protected ?ImportPreview $octoberCsvPreview = null;

    /** The review of the October QFX file. */
    protected ?ImportPreview $octoberQfxPreview = null;

    /** @return array{accounts: list<array<string, mixed>>, archived: list<array<string, mixed>>, rows: list<array<string, mixed>>, transfers: list<array<string, mixed>>} */
    protected function household(): array
    {
        return require base_path('tests/Support/HouseholdRows.php');
    }

    protected function buildTheHousehold(): void
    {
        $data = $this->household();
        $categories = app(CategoryService::class);
        $accounts = app(AccountService::class);

        // The starter categories, and one retired in August.
        $this->at('2026-08-01 09:00');
        $categories->installStarterSet();
        $video = $categories->add(CategoryGroup::query()->where('name', 'Fun')->firstOrFail(), 'Video rentals');
        $this->at('2026-08-02 09:00');
        $categories->retire($video);

        // Two old accounts, archived empty.
        foreach ($data['archived'] as $old) {
            $this->at('2026-01-01 09:00');
            $account = $accounts->add($old['name'], AccountKind::from($old['kind']), Money::zero(), '2026-01-01', $old['institution'], $old['last_four']);
            $this->at($old['archived'].' 09:00');
            $accounts->archive($account);
        }

        // The eight accounts, each opened at its balance at the end of September 30.
        $this->at('2026-09-26 18:00');
        foreach ($data['accounts'] as $row) {
            $this->accounts[$row['key']] = $accounts->add(
                $row['name'],
                AccountKind::from($row['kind']),
                Money::ofMinor($row['sep30']),
                '2026-09-30',
                $row['institution'],
                $row['last_four'],
            );
        }

        $this->importTheAutumn($data);
    }

    /**
     * From September 26 to October 24, 2026: the five statement files, the
     * categories, names and memos, the four transfers and the two
     * transactions typed by hand, as the mockups show them. The twelve-month
     * fixture (BuildsTheYear) takes the same steps after its own year.
     *
     * @param  array<string, mixed>  $data  HouseholdRows.php
     */
    protected function importTheAutumn(array $data): void
    {
        $imports = app(ImportService::class);

        // September 26: the card's QFX file, matched by choosing the account once (KM11).
        $this->at('2026-09-26 18:48');
        $this->import('lakeshore-sep-2026.qfx', accounts: [1 => $this->accounts['visa']->id]);

        // October 3: the September CSV file for Everyday Checking, then names and categories.
        $this->at('2026-10-03 20:15');
        $this->import('northfield-checking-sep-2026.csv', $this->accounts['chk']->id);
        $this->at('2026-10-03 20:30');
        $this->settle($data['rows'], 'csv-sep');

        // October 23: the Mastercard's CSV file, purchases written as plus amounts.
        $this->at('2026-10-23 19:05');
        $this->import('pinecrest-activity-2026-10-23.csv', $this->accounts['mc']->id);
        $this->at('2026-10-23 19:10');
        $this->settle($data['rows'], 'mc-oct');

        // October 24, 9:30: the QFX file with the card and the savings account.
        $this->at('2026-10-24 09:30');
        $request = ImportRequest::fromFile($this->sample('lakeshore-oct-2026.qfx'));
        $this->octoberQfxPreview = $imports->preview($request);
        $this->imports['lakeshore-oct-2026.qfx'] = $imports->commit($request->with(['accounts' => [2 => $this->accounts['emg']->id]]));
        $this->at('2026-10-24 09:35');
        $this->settle($data['rows'], 'qfx-oct');

        // 9:41: the October CSV file for Everyday Checking. Its columns changed, so
        // the column step shows Keep's guess, which is accepted as it is.
        $this->at('2026-10-24 09:41');
        $request = ImportRequest::fromFile($this->sample('northfield-checking-oct-2026.csv'), $this->accounts['chk']->id);
        $this->octoberCsvPreview = $imports->preview($request);
        $this->imports['northfield-checking-oct-2026.csv'] = $imports->commit($request->with(['columns' => $this->octoberCsvPreview->columns]));

        // 10:02: the groceries ticked together; then the rest, one category at a time.
        $this->at('2026-10-24 10:02');
        $october = array_values(array_filter($data['rows'], static fn (array $r): bool => $r['source'] === 'csv-oct'));
        $this->categorize(array_filter($october, static fn (array $r): bool => $r['category'] === 'Food › Groceries'));
        $this->at('2026-10-24 10:05');
        $this->categorize(array_filter($october, static fn (array $r): bool => $r['category'] !== 'Food › Groceries'));

        // 10:09 and 10:12: payees renamed, memos written.
        $this->at('2026-10-24 10:09');
        $this->rename($october);
        $this->at('2026-10-24 10:12');
        $this->memos($october);

        // 10:20: the four transfers.
        $this->at('2026-10-24 10:20');
        $transfers = app(TransferService::class);

        foreach ($data['transfers'] as $transfer) {
            $out = $this->transaction($transfer['from'], $transfer['date'], $transfer['from_bank'], -$transfer['amount']);
            $to = $this->accounts[$transfer['to']];

            if ($transfer['to_source'] === 'marked') {
                $transfers->markWithNewSide($out, $to, $transfer['to_payee']);
            } else {
                $transfers->link($out, $transfers->candidates($out, $to)->first() ?? throw new RuntimeException('No other side found for '.$transfer['from_bank']));
            }
        }

        // 10:30: the two typed by hand.
        $this->at('2026-10-24 10:30');
        foreach (array_filter($data['rows'], static fn (array $r): bool => $r['source'] === 'manual') as $row) {
            app(TransactionService::class)->add(
                $this->accounts[$row['account']],
                $row['date'],
                AmountEntry::read(AmountEntry::OUT, Money::ofMinor(abs($row['amount']))->toPlainString()),
                $row['payee'],
                $this->category($row['category'])->id,
                $row['memo'],
            );
        }

        $this->at('2026-10-24 12:00');
    }

    protected function at(string $moment): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($moment, 'UTC'));
        Carbon::setTestNow(Carbon::parse($moment, 'UTC'));
    }

    protected function sample(string $name): string
    {
        return base_path('tests/fixtures/imports/'.$name);
    }

    /**
     * Import a sample file, with the choices given.
     *
     * @param  array<int, int|string>  $accounts
     */
    protected function import(string $file, ?int $accountId = null, array $accounts = []): Import
    {
        $request = ImportRequest::fromFile($this->sample($file), $accountId)->with(['accounts' => $accounts]);

        return $this->imports[$file] = app(ImportService::class)->commit($request);
    }

    /** "Food › Groceries" as a category. */
    protected function category(?string $label): ?Category
    {
        if ($label === null) {
            return null;
        }

        [$group, $name] = explode(" \u{203A} ", $label);

        return Category::query()
            ->whereHas('group', fn ($q) => $q->where('name', $group))
            ->where('name', $name)
            ->firstOrFail();
    }

    /** A transaction found by account, date, the bank's text (or payee) and amount in cents. */
    protected function transaction(string $account, string $date, ?string $text, int $amount): Transaction
    {
        return Transaction::query()
            ->where('account_id', $this->accounts[$account]->id)
            ->where('date', $date)
            ->where('amount_minor', $amount)
            ->where(fn ($q) => $q->where('bank_text', $text)->orWhere('payee', $text))
            ->firstOrFail();
    }

    /**
     * Give each row its category, payee and memo, one transaction at a time.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function settle(array $rows, string $source): void
    {
        foreach (array_filter($rows, static fn (array $r): bool => $r['source'] === $source) as $row) {
            $transaction = $this->transaction($row['account'], $row['date'], $row['bank'], $row['amount']);
            $changes = ['category_id' => $this->category($row['category'])?->id];

            if ($row['payee'] !== $row['bank']) {
                $changes['payee'] = $row['payee'];
            }

            if ($row['memo'] !== null && $row['memo'] !== $transaction->memo) {
                $changes['memo'] = $row['memo'];
            }

            app(TransactionService::class)->edit($transaction, $changes);
        }
    }

    /**
     * Set categories in bulk, one batch per category (plan item 8).
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function categorize(array $rows): void
    {
        $byCategory = [];

        foreach ($rows as $row) {
            if ($row['category'] !== null) {
                $byCategory[$row['category']][] = $this->transaction($row['account'], $row['date'], $row['bank'], $row['amount'])->id;
            }
        }

        foreach ($byCategory as $label => $ids) {
            app(TransactionService::class)->categorize($ids, $this->category($label)->id);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function rename(array $rows): void
    {
        foreach ($rows as $row) {
            if ($row['payee'] !== $row['bank']) {
                app(TransactionService::class)->edit($this->transaction($row['account'], $row['date'], $row['bank'], $row['amount']), ['payee' => $row['payee']]);
            }
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function memos(array $rows): void
    {
        foreach ($rows as $row) {
            $transaction = $this->transaction($row['account'], $row['date'], $row['bank'], $row['amount']);

            if ($row['memo'] !== null && $row['memo'] !== $transaction->memo) {
                app(TransactionService::class)->edit($transaction, ['memo' => $row['memo']]);
            }
        }
    }
}
