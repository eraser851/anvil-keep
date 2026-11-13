<?php

namespace Tests\Feature\Fixes;

use App\Imports\PendingImports;
use App\Models\Import;
use App\Models\Transaction;
use App\Support\KeepException;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.8: a double-submitted import. The commit claims the
 * import first, by its waiting file's name, which the database takes once;
 * a second submit finds it claimed and inserts nothing.
 *
 * On SQLite two commits can't overlap (one writer at a time), so the race
 * that MySQL or MariaDB could allow is not reproduced here; these tests show
 * the claim itself, one commit after the other.
 */
class DoubleCommitTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_a_second_commit_of_the_same_waiting_import_is_refused(): void
    {
        $account = $this->account();
        $token = str_repeat('ab', 16);
        $request = $this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', null], ['2026-03-03', '-30.00', 'HARDWARE BARN', null]], token: $token);

        $first = $this->imports()->commit($request);
        $this->assertSame(2, $first->added_count);

        try {
            $this->imports()->commit($request->with(['keep' => [1, 2]]));
            $this->fail('The same waiting import was committed twice.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('already imported', $e->getMessage());
        }

        $this->assertSame(1, Import::query()->count());
        $this->assertSame(2, Transaction::query()->count());
    }

    public function test_the_review_claims_the_import_by_its_waiting_file(): void
    {
        $account = $this->account();
        $request = $this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', 'C1']]);
        $pending = app(PendingImports::class);
        $token = $pending->put('statement.ofx', $request->bytes, $account->id, 1);
        $found = $pending->find($token, 1);
        $found->bytes();

        // Both submits read the waiting file before either finished.
        $this->post(route('imports.pending.commit', $token))->assertRedirect();
        $this->assertSame($token, Import::query()->sole()->pending_token);

        $this->expectException(KeepException::class);
        $this->imports()->commit(PendingImports::request($found));
    }
}
