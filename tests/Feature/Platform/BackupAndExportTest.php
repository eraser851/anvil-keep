<?php

namespace Tests\Feature\Platform;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\SetupCode;
use Anvil\Platform\Transfer\Exporter;
use Anvil\Platform\Transfer\TableCatalog;
use App\Budget\BudgetService;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\Money;
use App\Reconcile\ReconciliationService;
use App\Recurring\RecurringService;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\Support\LoadsTheSample;
use Tests\TestCase;

/**
 * Backups and export carry Keep's tables (plan Part B item 10) through the
 * shared platform's modules, with the same encryption and key files as Anvil
 * Books. product.json leaves no table of Keep's out.
 */
class BackupAndExportTest extends TestCase
{
    use BuildsTheHousehold;
    use LoadsTheSample;
    use RunsOnEngines;

    private const KEEP_TABLES = [
        'accounts', 'account_ofx_ids', 'category_groups', 'categories', 'transactions', 'imports',
        'import_statements', 'import_rows', 'csv_mappings', 'remembered_deletions', 'activity_history',
        // Keep 0.2
        'keep_settings', 'rules', 'transaction_splits', 'budget_amounts', 'budget_rollovers', 'budget_moves',
        'recurring_items', 'recurring_occurrences', 'recurring_dismissals', 'sample_rows',
        // Keep 0.3
        'reconciliations',
    ];

    public function test_every_one_of_keeps_tables_travels_in_an_export_and_a_backup(): void
    {
        $names = TableCatalog::read(DB::connection())->names();

        foreach (self::KEEP_TABLES as $table) {
            $this->assertContains($table, $names, "{$table} is not carried by exports and backups.");
        }

        $this->assertNotContains('anvil_schema_fingerprint', $names);
        $this->assertNotContains('migrations', $names);
    }

    public function test_the_household_without_its_transfers_comes_back_identical_from_an_export(): void
    {
        $this->buildTheHousehold();
        $this->dropTheTransfers();
        $rows = $this->snapshot();

        $this->assertSame(70, count($rows['transactions']));

        [$exit, $output] = $this->runCommand('anvil:import', ['file' => $this->exportThenWipe()]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->get(route('home'))->assertOk();
    }

    public function test_a_backup_of_the_household_is_made_with_the_key_file_and_checked(): void
    {
        $this->buildTheHousehold();
        $this->assertTrue(BackupKeyFile::create(app(KeySource::class)->defaultKeyFilePath()));

        [$exit, $output] = $this->runCommand('anvil:backup');

        $this->assertSame(0, $exit, $output);
        $this->assertMatchesRegularExpression('/anvil-keep-backup-[0-9TZ-]+\.anvilbak/', $output);
    }

    public function test_the_household_without_its_transfers_is_backed_up_and_restored_identical(): void
    {
        $this->buildTheHousehold();
        $this->dropTheTransfers();
        $rows = $this->snapshot();

        $keyPath = app(KeySource::class)->defaultKeyFilePath();
        $this->assertTrue(BackupKeyFile::create($keyPath));
        [$exit, $output] = $this->runCommand('anvil:backup');
        $this->assertSame(0, $exit, $output);

        $backups = glob(dirname($keyPath).DIRECTORY_SEPARATOR.'backups'.DIRECTORY_SEPARATOR.'*.anvilbak') ?: [];
        $this->assertCount(1, $backups);

        // Somewhere the wipe below does not reach: the backup file and its key.
        $kept = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keep-backup-'.bin2hex(random_bytes(6));
        mkdir($kept, 0700, true);
        copy($backups[0], $kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
        copy($keyPath, $kept.DIRECTORY_SEPARATOR.'backup.key');
        $this->beforeApplicationDestroyed(static function () use ($kept): void {
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.key');
            @rmdir($kept);
        });

        $this->exportThenWipe();
        [$exit, $output] = $this->runCommand('anvil:backup:restore', [
            'file' => $kept.DIRECTORY_SEPARATOR.'backup.anvilbak',
            '--key-file' => $kept.DIRECTORY_SEPARATOR.'backup.key',
        ]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
    }

    /**
     * A transfer is two transactions that name each other (transfer_peer_id,
     * plan decision K3). The shared importer inserts a table that points at
     * itself parent rows first, and rows that point at each other go in with
     * those links empty and get them back once both are in (Anvil Books
     * 5183fa2; before it, this export was refused).
     */
    public function test_an_install_with_transfers_comes_back_from_an_export(): void
    {
        $this->buildTheHousehold();
        $rows = $this->snapshot();
        $this->assertGreaterThan(0, Transaction::query()->whereNotNull('transfer_peer_id')->count());

        [$exit, $output] = $this->runCommand('anvil:import', ['file' => $this->exportThenWipe()]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
    }

    /**
     * Keep 0.2's tables, every one with rows: the sample household (splits,
     * rules and the transactions they set, budgets, rollover, envelope moves,
     * recurring items and their occurrences, a dismissal, the household's
     * settings) comes back from an export exactly as it was.
     */
    public function test_the_sample_household_with_every_0_2_table_comes_back_from_an_export(): void
    {
        $this->loadTheSample();
        app(RecurringService::class)->dismiss('Interest Paid', 'in');
        app(HouseholdSettings::class)->setBudgetMode('envelope');
        $this->reconcileOneStatement();
        $rows = $this->snapshot();

        foreach (array_slice(self::KEEP_TABLES, 11) as $table) {
            $this->assertNotEmpty($rows[$table], "{$table} has rows to carry");
        }

        [$exit, $output] = $this->runCommand('anvil:import', ['file' => $this->exportThenWipe()]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->assertSame('$2,300.60', app(BudgetService::class)->envelope('2026-10')->toAssign->format());
    }

    // ---------------------------------------------------------------------

    /**
     * Keep 0.3: a statement of the sample's first account reconciled, so the
     * reconciliations table and the transactions' marks travel too.
     */
    private function reconcileOneStatement(): void
    {
        $service = app(ReconciliationService::class);
        $account = Account::query()->orderBy('id')->firstOrFail();
        $end = $account->opening_date->addDays(20)->format('Y-m-d');
        $reconciliation = $service->start($account, $end, Money::zero());
        $service->saveTicks($reconciliation, $service->rows($reconciliation)->modelKeys());
        $service->changeStatement($reconciliation, $end, $service->figures($reconciliation)->ticked);
        $service->finish($reconciliation);

        $this->assertGreaterThan(0, Transaction::query()->whereNotNull('reconciled_on')->count());
    }

    /** Every row of Keep's tables and users, as strings, in id order. */
    private function snapshot(): array
    {
        $snapshot = [];

        foreach (['users', ...self::KEEP_TABLES] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()
                ->map(static fn (object $row): array => array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, (array) $row))
                ->all();
        }

        return $snapshot;
    }

    private function exportThenWipe(): string
    {
        $folder = $this->dataDirectory().DIRECTORY_SEPARATOR.'exports';
        @mkdir($folder, 0700, true);
        $zip = app(Exporter::class)->export($folder.DIRECTORY_SEPARATOR.'export.zip')->path;

        // A new, empty install of the same version: the tables made, nothing in them, a setup code waiting.
        $moved = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keep-export-'.bin2hex(random_bytes(6)).'.zip';
        copy($zip, $moved);
        $this->beforeApplicationDestroyed(static fn () => @unlink($moved));

        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true], $output), $output->fetch());
        @unlink(app(InstallState::class)->path());
        @unlink(app(SettingsStore::class)->path());
        app(SetupCode::class)->current();

        foreach (self::KEEP_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }

        $this->assertTrue(Schema::hasTable('transactions'));

        return $moved;
    }

    /** Unlink the household's transfers, so no two rows point at each other. */
    private function dropTheTransfers(): void
    {
        Transaction::query()->update(['transfer_peer_id' => null]);
    }

    /** @return array{0: int, 1: string} */
    private function runCommand(string $command, array $parameters = []): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call($command, $parameters, $output);

        return [$exit, $output->fetch()];
    }
}
