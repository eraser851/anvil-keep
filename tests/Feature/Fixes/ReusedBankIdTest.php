<?php

namespace Tests\Feature\Fixes;

use App\Imports\PendingImports;
use App\Imports\RowStatus;
use App\Models\ImportRow;
use App\Models\Transaction;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.1 (plan decision W2): a bank id seen before no longer hides
 * a new row. The same id with the same date and amount is the same
 * transaction, as before; the same id with another date or amount is new,
 * with "The bank reused this id"; and every skipped row has "Import anyway".
 */
class ReusedBankIdTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_the_same_id_date_and_amount_is_still_already_in_keep(): void
    {
        $account = $this->account();
        $this->imports()->commit($this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', 'B1']]));

        $row = $this->imports()->preview($this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', 'B1']]))->statements[0]->rows[0];

        $this->assertSame(RowStatus::ALREADY, $row->status);
    }

    public function test_the_same_id_with_another_date_or_amount_is_a_new_row(): void
    {
        $account = $this->account();
        $this->imports()->commit($this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', 'B1'], ['2026-03-03', '-30.00', 'HARDWARE BARN', 'B2']]));

        // A bank that numbers each download from 1 again: another date, then another amount.
        $next = $this->ofx($account, [['2026-04-06', '-12.50', 'CORNER CAFE', 'B1'], ['2026-03-03', '-31.00', 'HARDWARE BARN', 'B2']]);
        $rows = $this->imports()->preview($next)->statements[0]->rows;

        $this->assertSame([RowStatus::ADDED, RowStatus::ADDED], [$rows[0]->status, $rows[1]->status]);
        $this->assertStringContainsString('The bank reused this id', (string) $rows[0]->reason);
        $this->assertStringContainsString('The bank reused this id', (string) $rows[1]->reason);

        $import = $this->imports()->commit($next);

        $this->assertSame(2, $import->added_count);
        $this->assertSame(4, Transaction::query()->where('account_id', $account->id)->count());
        $this->assertSame(['B1', 'B2', 'B1#2', 'B2#2'], Transaction::query()->orderBy('id')->pluck('fitid')->all());
    }

    public function test_a_row_already_in_keep_can_be_imported_anyway_at_the_review(): void
    {
        $account = $this->account();
        $request = $this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', 'B1']]);
        $this->imports()->commit($request);

        $import = $this->imports()->commit($request->with(['keep' => [1]]));

        $this->assertSame(1, $import->added_count);
        $this->assertSame(RowStatus::DUPLICATE_KEPT, ImportRow::query()->where('import_id', $import->id)->sole()->status);
        $this->assertSame(2, Transaction::query()->count());
    }

    public function test_a_row_already_in_keep_can_be_imported_anyway_after_the_import(): void
    {
        $account = $this->account();
        $request = $this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', 'B1']]);
        $this->imports()->commit($request);
        $second = $this->imports()->commit($request);
        $row = ImportRow::query()->where('import_id', $second->id)->sole();
        $this->assertSame(RowStatus::ALREADY, $row->status);

        $this->get(route('imports.show', $second))->assertOk()->assertSee('Import anyway');

        $this->post(route('imports.rows.keep', [$second, $row]))->assertRedirect(route('imports.show', $second));

        $this->assertSame(RowStatus::DUPLICATE_KEPT, $row->refresh()->status);
        $this->assertSame([1, 0], [$second->refresh()->added_count, $second->already_count]);
        $this->assertSame(2, Transaction::query()->count());
    }

    public function test_the_review_offers_import_anyway_for_every_skipped_row(): void
    {
        $account = $this->account();
        $request = $this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', 'B1']]);
        $this->imports()->commit($request);

        $token = app(PendingImports::class)->put('statement.ofx', $request->bytes, $account->id, 1);

        $this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSee('Rows Keep already has')
            ->assertSee('CORNER CAFE')
            ->assertSee('name="duplicate[1]"', false)
            ->assertSee('Import anyway');
    }
}
