<?php

namespace Tests\Feature\Reconcile;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Categories\CategoryService;
use App\Imports\Apps\CategoryMatch;
use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Models\Account;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Money\Money;
use App\Reconcile\Help;
use App\Reconcile\ReconciliationService;
use App\Support\KeepException;
use App\Transactions\TransactionService;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheYear;
use Tests\TestCase;

/**
 * Keep 0.3, plan decision W6, against the fixture (KEEP_0.3_PLAN.md, "done
 * when"): the Moreno household's twelve statements for Everyday Checking and
 * the Travel Rewards Visa, each reconciled to the cent through Keep's own
 * code, with the figures HouseholdStatements/expected.json works out without
 * it: the list each statement shows, the ticked balance, the difference, and
 * the help for October's missing fee, March's duplicate and June's balance
 * typed with two figures swapped. The last import's balance is offered.
 */
class HouseholdReconciliationTest extends TestCase
{
    use BuildsTheYear;
    use RunsOnEngines;

    public function test_all_twelve_statements_of_both_accounts_reconcile_to_the_cent(): void
    {
        $this->buildTheYear();
        $this->reconcileTheYear();
    }

    /**
     * Keep 0.3, plan decision W7, against the fixture: October's export is
     * the file expected.json works out (its header, its rows, the split's two
     * lines with one id, the reconciled dates, the memo that begins with "="
     * written as text), and imported back into a new install through the
     * mapped import, one account at a time, it gives the same transactions,
     * money in, money out and spending by category.
     */
    public function test_octobers_export_is_the_hand_worked_file_and_imports_back_to_the_same_totals(): void
    {
        $this->buildTheYear();
        // The year's 0.2 plans hold October's split (Costco: groceries and a kettle).
        $this->addTheYearsPlans();
        $this->reconcileTheYear();
        $expected = $this->statementsExpected();
        $e = $expected['export'];

        $zoo = Transaction::query()->where('account_id', $this->accounts['chk']->id)->where('date', '2026-10-12')->where('bank_text', 'OAKLAND ZOO TICKETS OAKLAND CA')->sole();
        app(TransactionService::class)->edit($zoo, ['memo' => $e['formula_safe']['memo']]);
        $costco = Transaction::query()->where('account_id', $this->accounts['chk']->id)->where('date', '2026-10-18')->where('bank_text', 'COSTCO WHSE #0123 SAN LEANDRO CA')->sole();

        $response = $this->get(route('spending.export.file', ['what' => 'list', 'month' => '2026-10']))->assertOk();
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="keep-transactions-2026-10.csv"', $response->headers->get('Content-Disposition'));
        $file = (string) $response->getContent();

        // UTF-8 with a byte-order mark, CRLF line ends.
        $this->assertStringStartsWith("\xEF\xBB\xBF", $file);
        $this->assertSame(0, preg_match("/(?<!\r)\n/", $file));
        $lines = explode("\r\n", rtrim(substr($file, 3), "\r\n"));
        $this->assertSame($e['header'], $lines[0]);

        // The fee typed while reconciling October is one more row and transaction than the hand-worked file.
        $rows = array_slice($lines, 1);
        $this->assertCount($e['rows'] + 1, $rows);
        $cells = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), $rows);
        $this->assertCount($e['transactions'] + 1, array_unique(array_column($cells, 10)));
        $this->assertCount($e['split_lines'], array_filter(array_column($cells, 11), static fn (string $v): bool => $v !== ''));
        $sum = 0;
        foreach (array_column($cells, 6) as $amount) {
            $sum += (int) str_replace('.', '', $amount);
        }
        $this->assertSame($e['sum_of_amounts'] - 200, $sum);

        foreach ($e['sample_rows'] as $sample) {
            $id = str_contains($sample, 'OAKLAND ZOO') ? $zoo->id : $costco->id;
            $this->assertContains(str_replace('{id}', (string) $id, $sample), $rows);
        }
        $this->assertStringContainsString($e['formula_safe']['written'], $file);

        // What Keep counts in October now, to compare with after the round trip.
        $before = app(Balances::class)->spendingMonth(2026, 10);
        $this->assertSame($expected['reports']['money_in_and_out']['months']['2026-10']['in'], $before->totalIn->minor());
        $this->assertSame($expected['reports']['money_in_and_out']['months']['2026-10']['out'] + 200, $before->totalOut->minor());
        $counts = ['all' => Transaction::query()->whereBetween('date', ['2026-10-01', '2026-10-31'])->count(), 'transfers' => Transaction::query()->whereBetween('date', ['2026-10-01', '2026-10-31'])->whereNotNull('transfer_peer_id')->count()];

        // A new install: the same accounts (opened the day before October) and categories, nothing in them.
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keep-export-'.bin2hex(random_bytes(6)).'.csv';
        file_put_contents($path, $file);
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        app(CategoryService::class)->installStarterSet();
        $accounts = [];

        foreach ($this->household()['accounts'] as $row) {
            $accounts[$row['name']] = app(AccountService::class)->add($row['name'], AccountKind::from($row['kind']), Money::zero(), '2026-09-30');
        }

        // The mapped import recognizes Keep's own columns; each account's rows, one import each.
        $imports = app(ImportService::class);
        $done = [];

        foreach ($accounts as $name => $account) {
            $request = ImportRequest::fromFile($path, $account->id)->with(['fileAccount' => $name]);
            $preview = $imports->preview($request);
            $this->assertSame('Anvil Keep transaction export', $preview->formatLabel);
            $map = [];
            foreach ($preview->app->categories() as $source) {
                $map[$source] = CategoryMatch::suggest($source, app(CategoryService::class)->choosable())?->id;
            }
            $this->assertNotContains(null, $map, 'every category suggested by its own name');

            // A transfer is ticked once its other account is in: then it links with that side.
            $transfers = [];
            foreach ($preview->statements[0]->rows as $row) {
                $to = $row->row->app?->transferTo;
                if ($row->adds() && $to !== null && isset($done[$to])) {
                    $transfers[$row->line()] = $accounts[$to]->id;
                }
            }

            $imports->commit($request->with(['categoryMap' => $map, 'transfers' => $transfers]));
            $done[$name] = true;
        }

        $after = app(Balances::class)->spendingMonth(2026, 10);
        $this->assertSame($counts, ['all' => Transaction::query()->count(), 'transfers' => Transaction::query()->whereNotNull('transfer_peer_id')->count()]);
        $this->assertSame([$before->totalIn->minor(), $before->totalOut->minor()], [$after->totalIn->minor(), $after->totalOut->minor()]);
        $by = static fn (array $totals): array => collect($totals)->mapWithKeys(fn ($t): array => [$t->label() => $t->amount->minor()])->sortKeys()->all();
        $this->assertSame($by($before->out), $by($after->out), 'spending by category');
        $this->assertSame($by($before->in), $by($after->in), 'money in by category');

        foreach ($expected['reports']['spending_by_category']['categories'] as $label => $byMonth) {
            if ($byMonth['2026-10'] !== 0) {
                $this->assertSame($byMonth['2026-10'], $by($after->out)[$label] ?? null, $label);
            }
        }

        // The memo opens as text beginning with "="; the split is one transaction with its two lines again.
        $this->assertTrue(Transaction::query()->where('memo', $e['formula_safe']['memo'])->exists());
        $split = Transaction::query()->where('bank_text', 'COSTCO WHSE #0123 SAN LEANDRO CA')->where('date', '2026-10-18')->with('splits')->sole();
        $this->assertSame(['Groceries and a new kettle', [-16859, -4499], [null, 'Electric kettle']], [$split->memo, $split->splits->pluck('amount_minor')->all(), $split->splits->pluck('memo')->all()]);
    }

    private function reconcileTheYear(): void
    {
        $expected = $this->statementsExpected();
        $service = app(ReconciliationService::class);
        $reconciled = 0;

        foreach (['chk', 'visa'] as $key) {
            $account = $this->accounts[$key];

            foreach ($expected['statements'][$key]['statements'] as $statement) {
                $case = "{$account->name}, {$statement['end']}";
                $scenario = match (true) {
                    $key === 'chk' && $statement['month'] === '2026-10' => 'fee',
                    $key === 'chk' && $statement['month'] === '2026-06' => 'transposed',
                    $key === 'visa' && $statement['month'] === '2026-03' => 'duplicate',
                    default => null,
                };

                $typedCopy = null;

                if ($scenario === 'duplicate') {
                    $d = $expected['reconciling']['duplicate']['typed'];
                    $typedCopy = app(TransactionService::class)->add($account, $d['date'], Money::ofMinor($d['amount']), $d['payee'], $this->category($d['category'])->id, $d['memo']);
                }

                $typedBalance = $scenario === 'transposed' ? $expected['reconciling']['transposed']['typed'] : $statement['closing'];
                $reconciliation = $service->start($account, $statement['end'], Money::ofMinor($typedBalance));

                $this->assertSame($statement['opening'], $service->startBalance($reconciliation)->minor(), "{$case}: where it starts");
                $this->assertSame($scenario === 'duplicate' ? $expected['reconciling']['duplicate']['list_shown'] : $statement['list_shown'], $service->rows($reconciliation)->count(), "{$case}: the list");

                $ticks = $this->find($account, $statement['on_statement']);
                $service->saveTicks($reconciliation, array_merge($ticks, $typedCopy === null ? [] : [$typedCopy->id]));
                $figures = $service->figures($reconciliation);

                if ($scenario === 'duplicate') {
                    $this->assertSame($expected['reconciling']['duplicate']['ticked_everything']['ticked_balance'], $figures->ticked->minor(), "{$case}: ticked with the copy");
                    $this->assertSame($expected['reconciling']['duplicate']['ticked_everything']['difference'], $figures->difference()->minor());
                    $this->assertHelp($expected['reconciling']['duplicate']['help'], $service->help($reconciliation), $reconciliation);
                    $this->get(route('reconciliations.show', $reconciliation))->assertOk()
                        ->assertSee('A difference of $27.23')
                        ->assertSee('Two ticked rows look like one purchase.')
                        ->assertSee('Delete the one I typed');

                    // "Delete the one I typed": the difference is $0.00.
                    app(TransactionService::class)->delete($typedCopy);
                    $figures = $service->figures($reconciliation);
                    $this->assertSame($expected['reconciling']['duplicate']['after']['ticked_balance'], $figures->ticked->minor());
                } elseif ($scenario === 'transposed') {
                    $t = $expected['reconciling']['transposed'];
                    $this->assertSame($t['difference'], $figures->difference()->minor(), "{$case}: the balance typed with two figures swapped");
                    $this->assertHelp($t['help'], $service->help($reconciliation), $reconciliation);
                    $this->assertSame($t['statement_says'], $service->help($reconciliation)->balanceMayBe?->minor(), 'the balance it may be');
                    $this->get(route('reconciliations.show', $reconciliation))->assertOk()
                        ->assertSee("A difference of \u{2212}\$36.00")
                        ->assertSee('Two figures may be swapped.')
                        ->assertSee('The balance you typed, <span class="amount">$2,315.48</span>: check it against the statement; it may say <span class="amount">$2,351.48</span>', false)
                        ->assertSee('Brightline Logistics');

                    // Typed as the statement prints it: the difference is $0.00.
                    $service->changeStatement($reconciliation, $statement['end'], Money::ofMinor($t['statement_says']));
                    $figures = $service->figures($reconciliation);
                } elseif ($scenario === 'fee') {
                    $fee = $expected['reconciling']['bank_fee'];
                    $this->assertSame($statement['ticked_balance'], $figures->ticked->minor(), "{$case}: ticked");
                    $this->assertSame(-200, $figures->difference()->minor(), "{$case}: the -\$2.00 difference");
                    $this->assertHelp($fee['help'], $service->help($reconciliation), $reconciliation);
                    $this->get(route('reconciliations.show', $reconciliation))->assertOk()
                        ->assertSee('Everyday Checking · statement ending October 20, 2026')
                        ->assertSee('$4,645.83')
                        ->assertSee("A difference of \u{2212}\$2.00")
                        ->assertSee('Nothing in Keep is $2.00.')
                        ->assertSee('43 of 45 ticked')
                        ->assertSee('Add it and tick it');

                    $this->expectFinishRefused($service, $reconciliation);

                    // The fee, typed as the statement shows it, and ticked.
                    $added = $fee['after']['added'][0];
                    $service->addMissing($reconciliation, $added['date'], Money::ofMinor($added['amount']), $added['payee'], null, $added['memo']);
                    $figures = $service->figures($reconciliation);
                    $this->assertSame($fee['after']['ticked_balance'], $figures->ticked->minor());
                } else {
                    $this->assertSame($statement['ticked_balance'], $figures->ticked->minor(), "{$case}: ticked");
                }

                $this->assertSame(0, $figures->difference()->minor(), "{$case}: the difference");
                $service->finish($reconciliation);
                $reconciled++;

                $this->assertSame(Reconciliation::FINISHED, $reconciliation->refresh()->state);
                $this->assertSame($statement['closing'], $reconciliation->closing_balance_minor);
                $this->assertSame(
                    $statement['to_tick'] + ($scenario === 'fee' ? 1 : 0),
                    Transaction::query()->where('reconciliation_id', $reconciliation->id)->where('reconciled_on', $statement['end'])->count(),
                    "{$case}: reconciled with the statement's date",
                );
            }
        }

        $this->assertSame(24, $reconciled);

        // What stays outstanding after October: the check and the coffee, for November's statement.
        $outstanding = Transaction::query()->where('account_id', $this->accounts['chk']->id)->whereNull('reconciled_on')->where('date', '<=', '2026-10-20')->orderBy('date')->pluck('amount_minor')->all();
        $this->assertSame(array_column($expected['reconciling']['bank_fee']['still_outstanding'], 'amount'), $outstanding);
        $this->assertSame($expected['reconciling']['bank_fee']['after']['keep_balance_on_end'], app(Balances::class)->on($this->accounts['chk'], '2026-10-20')->minor());

        // The card's last import carried a balance: offered for the next statement, never filled in.
        $offer = $expected['reconciling']['ofx_balance_offered'];
        $last = $service->lastImportBalance($this->accounts['visa']);
        $this->assertSame([$offer['balance'], $offer['as_of'], $offer['file']], [$last['balance']->minor(), $last['date'], $last['file']]);
        $this->assertSame($offer['keep_balance_that_day'], app(Balances::class)->on($this->accounts['visa'], $offer['as_of'])->minor());
    }

    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function statementsExpected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdStatements/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The account's transactions for the statement's rows, by date, amount
     * and the bank's text (or the payee of one typed by hand), each used once.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    private function find(Account $account, array $rows): array
    {
        $ids = [];

        foreach ($rows as $row) {
            $found = Transaction::query()->where('account_id', $account->id)->where('date', $row['date'])->where('amount_minor', $row['amount'])
                ->when(isset($row['bank']), fn ($q) => $q->where('bank_text', $row['bank']), fn ($q) => $q->whereNull('bank_text')->where('payee', $row['payee']))
                ->whereNotIn('id', $ids)
                ->orderBy('id')
                ->first();

            $this->assertNotNull($found, 'No transaction for '.json_encode($row));
            $ids[] = $found->id;
        }

        return $ids;
    }

    /** @param array<string, mixed> $expected */
    private function assertHelp(array $expected, Help $help, Reconciliation $reconciliation): void
    {
        $row = static fn (Transaction $t): array => [$t->date->format('Y-m-d'), $t->payee, $t->amount_minor];
        $want = static fn (array $r): array => [$r['date'], $r['payee'], $r['amount']];

        $this->assertSame($expected['difference'], $help->difference->minor());
        $this->assertSame(
            array_map(static fn (array $r): array => [...$want($r), $r['state']], $expected['amount_is_the_difference']),
            array_map(static fn (array $e): array => [...$row($e['transaction']), $e['ticked'] ? 'ticked' : 'unticked'], $help->amountIsTheDifference),
            'an amount equal to the difference',
        );
        $this->assertSame(
            array_map(static fn (array $pair): array => [$want($pair[0]), $want($pair[1])], $expected['duplicates']),
            array_map(static fn (array $pair): array => [$row($pair[0]), $row($pair[1])], $help->duplicates),
            'a duplicate pair',
        );

        if ($expected['two_figures_swapped'] === null) {
            $this->assertNull($help->swappedRows, 'two figures swapped');
        } else {
            $this->assertSame(
                array_map(static fn (array $r): array => [...$want($r), $r['statement_may_say']], $expected['two_figures_swapped']['rows']),
                array_map(static fn (array $e): array => [...$row($e['transaction']), $e['may_say']->minor()], $help->swappedRows),
                'two figures swapped',
            );
            $this->assertSame($expected['two_figures_swapped']['typed_balance'], $help->typedBalance->minor());
        }

        $this->assertSame(array_map($want, $expected['unticked_near_the_date']), array_map($row, $help->untickedNearTheDate), 'unticked near the date');
    }

    private function expectFinishRefused(ReconciliationService $service, Reconciliation $reconciliation): void
    {
        try {
            $service->finish($reconciliation);
            $this->fail('Finished with a difference.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('exactly $0.00', $e->getMessage());
        }

        $this->assertSame(Reconciliation::OPEN, $reconciliation->refresh()->state);
    }
}
