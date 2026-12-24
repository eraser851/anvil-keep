<?php

namespace Tests\Feature\People;

use App\Attachments\AttachmentService;
use App\Invest\Prices;
use App\Models\Account;
use App\Models\Security;
use App\Models\Transaction;
use App\Money\Money;
use App\Money\Price;
use App\Reconcile\ReconciliationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\Support\BuildsTheTaxYear;
use Tests\Support\HouseholdRoles;
use Tests\Support\MakesReceipts;
use Tests\Support\PermissionsMatrix;
use Tests\TestCase;

/**
 * "Done when › People" of Keep 0.7: a viewer changes nothing. Every request
 * that is not a GET is sent by a viewer to rows that exist, on the fixture's
 * whole tax year: each is refused, and not one row of the database and not one
 * file of the data folder is different afterwards. The matrix itself is walked
 * with rows that don't exist (PermissionsMatrixTest). The few that are let
 * through are named here, so another one can't be added without this failing.
 */
class ViewerChangesNothingTest extends TestCase
{
    use BuildsThePlan;
    use BuildsTheTaxYear;
    use MakesReceipts;
    use RunsOnEngines;

    /** What a viewer may send: the package without documents, and what is their own (signing in and out, the lock, their look, a first password). */
    private const LET_THROUGH = [
        'POST /first-sign-in',
        'POST /lock',
        'POST /lock/now',
        'POST /login',
        'POST /logout',
        'POST /settings/appearance',
        'POST /settings/appearance/use-everyone',
        'POST /taxes/package',
    ];

    /** Answered as for anyone, whoever asks: setup is over, and an address that is no page. */
    private const NOT_ABOUT_PEOPLE = ['setup', 'not-found'];

    /** @var array<string, string> the name in the address => the table its row is in, or a word of its own */
    private const ROWS = [
        'account' => 'accounts', 'activity' => 'investment_activities', 'attachment' => 'attachments', 'category' => 'categories',
        'document' => 'tax_documents', 'entry' => 'goal_entries', 'goal' => 'goals', 'import' => 'imports', 'payment' => 'tax_payments',
        'person' => 'household_people', 'planned' => 'planned_items', 'price' => 'security_prices', 'reconciliation' => 'reconciliations',
        'row' => 'import_rows', 'rule' => 'rules', 'security' => 'securities', 'tag' => 'tax_tags', 'target' => 'tax_targets', 'transaction' => 'transactions',
    ];

    public function test_every_change_a_viewer_sends_to_rows_that_exist_is_refused_and_changes_nothing(): void
    {
        $this->buildTheTaxYear();
        $this->addTheTaxYearsInvestments();
        $this->addThePlan();
        app(ReconciliationService::class)->start(Account::query()->where('name', 'Joint Savings')->sole(), '2026-10-20', Money::of('12650.00'));
        app(AttachmentService::class)->add(Transaction::query()->firstOrFail(), 'r.pdf', $this->receiptPdf());
        app(Prices::class)->add((int) Security::query()->min('id'), '2026-10-01', Price::of('12.34'));
        $sam = HouseholdRoles::make()['sam'];
        $matrix = PermissionsMatrix::matrix();
        $before = $this->everything();
        $wrong = $through = $noRow = [];
        $refused = 0;

        foreach (PermissionsMatrix::routes() as $key => $route) {
            [$method] = explode(' ', $key);
            $rule = $matrix['routes'][$key];

            if ($method === 'GET' || in_array($rule, self::NOT_ABOUT_PEOPLE, true)) {
                continue;
            }

            if ($matrix['rules'][$rule]['viewer'] !== 'refused') {
                $through[] = $key;

                continue;
            }

            $uri = preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($route, $key, &$noRow): string {
                if (in_array($m[1], ['token', 'kind', 'path'], true)) {
                    return ['token' => str_repeat('f', 32), 'kind' => 'buy', 'path' => 'a.txt'][$m[1]];
                }

                $table = $m[1] === 'item' ? (str_contains($route->uri(), 'gifts/') ? 'tax_manual_items' : 'recurring_items') : self::ROWS[$m[1]] ?? $this->fail("No table for {$key}.");
                $id = DB::table($table)->min('id');

                if ($id === null) {
                    $noRow[$table] = true;
                }

                return (string) ($id ?? 1);
            }, $route->uri());

            Auth::forgetGuards();
            $status = $this->actingAs($sam)->call($method, '/'.$uri, ['name' => 'Changed by a viewer', 'amount' => '1.00', 'confirm' => '1'])->getStatusCode();
            $refused++;

            if ($status !== 403) {
                $wrong[] = "{$key}: {$status}";
            }
        }

        sort($through);
        $this->assertSame([], $wrong);
        $this->assertSame(self::LET_THROUGH, $through);
        $this->assertGreaterThan(100, $refused);
        $this->assertSame([], array_keys($noRow), 'The fixture has a row for every address.');
        $this->assertSame($before, $this->everything());

        // The one of those that is about the household's records: made without documents, refused with them, and no record changes.
        $this->actingAs($sam)->post('/taxes/package', ['year' => 2026, 'sections' => ['tags']])->assertOk();
        $this->actingAs($sam)->post('/taxes/package', ['year' => 2026, 'sections' => ['tags'], 'documents' => '1'])->assertForbidden();
        $after = $this->everything();
        unset($before['tax_packages'], $after['tax_packages'], $before['activity_history'], $after['activity_history']);
        $this->assertSame($before, $after);
    }

    /** @return array<string, string> each table's rows and each file of the data folder, as a hash; what a request leaves behind for itself is not in it */
    private function everything(): array
    {
        $all = [];

        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), false) as $table) {
            if (! in_array($table, ['sessions', 'cache', 'cache_locks'], true)) {
                $all[$table] = hash('sha256', (string) json_encode(DB::table($table)->get()->map(static fn (object $row): string => (string) json_encode($row, JSON_PARTIAL_OUTPUT_ON_ERROR))->sort()->values()));
            }
        }

        foreach (['vault', 'attachments', 'backups'] as $folder) {
            foreach (is_dir($this->dataDirectory().'/'.$folder) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dataDirectory().'/'.$folder, \FilesystemIterator::SKIP_DOTS)) : [] as $file) {
                $all[$file->getPathname()] = (string) hash_file('sha256', $file->getPathname());
            }
        }

        ksort($all);

        return $all;
    }
}
