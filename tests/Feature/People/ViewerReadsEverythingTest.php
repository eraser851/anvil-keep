<?php

namespace Tests\Feature\People;

use App\Models\Account;
use App\Models\HouseholdPerson;
use App\Models\TaxDocument;
use App\Models\User;
use App\Money\Money;
use App\People\Role;
use App\Reconcile\ReconciliationService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\Support\BuildsTheTaxYear;
use Tests\Support\PermissionsMatrix;
use Tests\TestCase;

/**
 * Every page the matrix lets a viewer read, opened by one on the fixture's
 * whole tax year, with real rows in the addresses: each opens, and none
 * writes a row (Keep 0.7, "a viewer changes nothing"). The matrix itself is
 * walked with rows that don't exist.
 */
class ViewerReadsEverythingTest extends TestCase
{
    use BuildsThePlan;
    use BuildsTheTaxYear;
    use RunsOnEngines;

    public function test_every_page_a_viewer_reads_opens_and_writes_nothing(): void
    {
        $this->buildTheTaxYear();
        $this->addTheTaxYearsInvestments();
        $this->addThePlan();
        app(ReconciliationService::class)->start(Account::query()->where('name', 'Joint Savings')->sole(), '2026-10-20', Money::of('12650.00'));
        User::query()->find(1) ?? User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => Hash::make('a long test password')]);
        $sam = User::query()->create(['name' => 'Sam Moreno', 'email' => 'sam@example.test', 'password' => Hash::make('a long test password')]);
        HouseholdPerson::query()->create(['user_id' => $sam->id, 'role' => Role::Viewer, 'active' => true]);

        // A document removed long ago waits for someone who may delete it.
        $old = TaxDocument::query()->whereNull('removed_at')->firstOrFail();
        $old->forceFill(['removed_at' => now()->subDays(60)])->save();

        $first = static fn (string $table): ?string => (string) DB::table($table)->min('id') ?: null;
        $holding = DB::table('lots')->orderBy('id')->first();
        $ids = [
            'account' => $first('accounts'), 'transaction' => $first('transactions'), 'import' => $first('imports'),
            'reconciliation' => $first('reconciliations'), 'category' => $first('categories'), 'goal' => $first('goals'),
            'plan' => $first('debt_plans'), 'tag' => $first('tax_tags'), 'document' => (string) TaxDocument::query()->whereNull('removed_at')->min('id'),
        ];

        $writes = [];
        DB::listen(static function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1 && preg_match('/\b(sessions|cache|cache_locks)\b/', $query->sql) !== 1) {
                $writes[] = $query->sql;
            }
        });

        $matrix = PermissionsMatrix::matrix();
        $wrong = [];
        $opened = 0;

        foreach (PermissionsMatrix::routes() as $key => $route) {
            if ($matrix['routes'][$key] !== 'read') {
                continue;
            }

            $uri = strtr($route->uri(), ['holdings/{account}/{security}' => "holdings/{$holding->account_id}/{$holding->security_id}"]);
            $uri = (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => $ids[$m[1]] ?? 'none', $uri);

            if (str_contains($uri, 'none')) {
                $wrong[] = "{$key}: the fixture has no row for it";

                continue;
            }

            $writes = [];
            $response = $this->actingAs($sam)->get('/'.ltrim($uri, '/'));
            $opened++;

            // Opened, or sent on to another page a viewer may read; asked wrongly (an export with no dates) is not a refusal.
            if (in_array($response->getStatusCode(), [401, 403, 404, 500], true) || $writes !== []) {
                $wrong[] = "{$key} ({$uri}): {$response->getStatusCode()}, ".implode('; ', $writes);
            }
        }

        $this->assertSame([], $wrong);
        $this->assertSame(array_count_values($matrix['routes'])['read'], $opened);
        $this->assertNotNull(TaxDocument::query()->find($old->id));
    }
}
