<?php

namespace Tests\Feature\Fixes;

use App\History\History;
use App\Imports\PendingImports;
use App\Imports\RowStatus;
use App\Models\ImportRow;
use App\Models\Transaction;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.5 (plan decision W4): a transaction typed by hand and its
 * row in the bank's file. The review offers "Looks like one you typed" for
 * the same account and amount within 5 days, not ticked. Matching keeps your
 * category, payee and memo, takes the bank's text and id, is in the history,
 * and is undone with the import.
 */
class HandTypedMatchTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_the_review_offers_the_typed_one_not_ticked(): void
    {
        $account = $this->account();
        $typed = $this->typed($account, '2026-03-04', '-42.17', 'Corner market', $this->starter('Food › Groceries'), 'Milk and bread');
        $request = $this->ofx($account, [['2026-03-06', '-42.17', 'CORNER MARKET #12', 'T1'], ['2026-03-07', '-9.99', 'STREAMBOX', 'T2']]);

        $rows = $this->imports()->preview($request)->statements[0]->rows;

        $this->assertSame(RowStatus::ADDED, $rows[0]->status);
        $this->assertSame($typed->id, $rows[0]->typed?->id);
        $this->assertNull($rows[1]->typed);

        $token = app(PendingImports::class)->put('statement.ofx', $request->bytes, $account->id, 1);
        $page = $this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSee('Looks like one you typed')
            ->assertSee('name="match[1]" value="'.$typed->id.'"', false)
            ->getContent();
        $this->assertStringNotContainsString('name="match[1]" value="'.$typed->id.'" checked', $page);

        // Not ticked: imported as a new transaction, as before.
        $this->post(route('imports.pending.commit', $token))->assertRedirect();
        $this->assertSame(3, Transaction::query()->count());
    }

    public function test_matching_keeps_yours_takes_the_banks_and_is_undone_with_the_import(): void
    {
        $account = $this->account();
        $groceries = $this->starter('Food › Groceries');
        $typed = $this->typed($account, '2026-03-04', '-42.17', 'Corner market', $groceries, 'Milk and bread');
        $request = $this->ofx($account, [['2026-03-06', '-42.17', 'CORNER MARKET #12', 'T1']]);

        $token = app(PendingImports::class)->put('statement.ofx', $request->bytes, $account->id, 1);
        $this->post(route('imports.pending.commit', $token), ['match' => [1 => $typed->id]])->assertRedirect();

        $this->assertSame(1, Transaction::query()->count());
        $typed->refresh();
        $this->assertSame(['Corner market', $groceries->id, 'Milk and bread', 'CORNER MARKET #12', 'T1', '2026-03-04'], [$typed->payee, $typed->category_id, $typed->memo, $typed->bank_text, $typed->fitid, $typed->date->format('Y-m-d')]);

        $row = ImportRow::query()->sole();
        $this->assertSame([RowStatus::MATCHED, $typed->id], [$row->status, $row->transaction_id]);
        $this->assertSame('transaction.matched', History::of('transaction', $typed->id)->first()->action);
        $this->get(route('transactions.edit', $typed))->assertOk()->assertSee('Matched with row 1 of');

        // The next download of the same row is already in Keep.
        $this->assertSame(RowStatus::ALREADY, $this->imports()->preview($request)->statements[0]->rows[0]->status);

        // Undone with the import: the typed one stays, as you typed it.
        $this->get(route('imports.undo', $row->import))->assertOk()->assertSee('except that the one this import matched with the bank');
        $this->imports()->undo($row->import);
        $typed->refresh();
        $this->assertSame([null, null, 'Corner market', $groceries->id], [$typed->bank_text, $typed->fitid, $typed->payee, $typed->category_id]);
        $this->assertSame('transaction.unmatched', History::of('transaction', $typed->id)->first()->action);
        $this->assertSame(1, Transaction::query()->count());
    }

    public function test_only_the_same_account_and_amount_within_five_days_is_offered(): void
    {
        $account = $this->account();
        $other = $this->account('Savings');
        $this->typed($account, '2026-03-01', '-42.17', 'Too early');
        $this->typed($account, '2026-03-06', '-42.18', 'Another amount');
        $this->typed($other, '2026-03-06', '-42.17', 'Another account');

        $row = $this->imports()->preview($this->ofx($account, [['2026-03-07', '-42.17', 'CORNER MARKET #12', 'T1']]))->statements[0]->rows[0];

        $this->assertSame(RowStatus::ADDED, $row->status);
        $this->assertNull($row->typed);
    }
}
