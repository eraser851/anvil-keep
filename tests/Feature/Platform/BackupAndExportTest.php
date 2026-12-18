<?php

namespace Tests\Feature\Platform;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\SetupCode;
use Anvil\Platform\Transfer\Exporter;
use Anvil\Platform\Transfer\TableCatalog;
use App\Attachments\AttachmentService;
use App\Budget\BudgetService;
use App\Invest\Lots;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\Money;
use App\Reconcile\ReconciliationService;
use App\Recurring\RecurringService;
use App\Settings\HouseholdSettings;
use App\Taxes\DocumentService;
use App\Taxes\ManualItemService;
use App\Taxes\PaymentService;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use App\Vault\Vault;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\Support\InvestFixture;
use Tests\Support\LoadsTheSample;
use Tests\Support\MakesReceipts;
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
    use MakesReceipts;
    use RunsOnEngines;

    private const KEEP_TABLES = [
        'accounts', 'account_ofx_ids', 'category_groups', 'categories', 'transactions', 'imports',
        'import_statements', 'import_rows', 'csv_mappings', 'remembered_deletions', 'activity_history',
        // Keep 0.2
        'keep_settings', 'rules', 'transaction_splits', 'budget_amounts', 'budget_rollovers', 'budget_moves',
        'recurring_items', 'recurring_occurrences', 'recurring_dismissals', 'sample_rows',
        // Keep 0.3
        'reconciliations',
        // Keep 0.4
        'goals', 'goal_entries', 'debt_terms', 'debt_plans', 'debt_plan_debts', 'planned_items', 'attachments',
        // Keep 0.5
        'securities', 'security_prices', 'investment_activities', 'lot_picks', 'holding_methods', 'lots', 'sale_pieces', 'investment_mappings',
        // Keep 0.6
        'tax_tags', 'tax_tag_links', 'tax_tag_dismissals', 'tax_payments', 'tax_targets', 'tax_manual_items',
        'vault_keys', 'stored_files', 'tax_documents', 'tax_document_links', 'tax_packages',
    ];

    /** Keep 0.4's new tables (KEEP_0.4_PLAN.md, section I). */
    private const KEEP_0_4_TABLES = ['goals', 'goal_entries', 'debt_terms', 'debt_plans', 'debt_plan_debts', 'planned_items', 'attachments'];

    /** Keep 0.5's new tables (KEEP_0.5_PLAN.md, section K). */
    private const KEEP_0_5_TABLES = ['securities', 'security_prices', 'investment_activities', 'lot_picks', 'holding_methods', 'lots', 'sale_pieces', 'investment_mappings'];

    /** Keep 0.6's new tables (KEEP_0.6_PLAN.md, section I; the vault's and the package's from steps 7 and 9). */
    private const KEEP_0_6_TABLES = ['tax_tags', 'tax_tag_links', 'tax_tag_dismissals', 'tax_payments', 'tax_targets', 'tax_manual_items', 'vault_keys', 'stored_files', 'tax_documents', 'tax_document_links', 'tax_packages'];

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

        foreach (array_diff(array_slice(self::KEEP_TABLES, 11), self::KEEP_0_4_TABLES, self::KEEP_0_5_TABLES, self::KEEP_0_6_TABLES) as $table) {
            $this->assertNotEmpty($rows[$table], "{$table} has rows to carry");
        }

        [$exit, $output] = $this->runCommand('anvil:import', ['file' => $this->exportThenWipe()]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->assertSame('$2,300.60', app(BudgetService::class)->envelope('2026-10')->toAssign->format());
    }

    /**
     * Keep 0.4's seven new tables, every one with rows, and the new columns of
     * the four changed tables set away from their defaults, come back from an
     * export and from a backup exactly as they were. (This proves the
     * attachments' rows; their files are proved by the test above it.)
     */
    public function test_keep_0_4s_tables_and_columns_come_back_from_an_export_and_a_backup(): void
    {
        $this->buildTheHousehold();
        $this->addKeep04Rows();
        $rows = $this->snapshot();

        foreach (self::KEEP_0_4_TABLES as $table) {
            $this->assertNotEmpty($rows[$table], "{$table} has rows to carry");
        }

        $keyPath = app(KeySource::class)->defaultKeyFilePath();
        $this->assertTrue(BackupKeyFile::create($keyPath));
        [$exit, $output] = $this->runCommand('anvil:backup');
        $this->assertSame(0, $exit, $output);
        $backups = glob(dirname($keyPath).DIRECTORY_SEPARATOR.'backups'.DIRECTORY_SEPARATOR.'*.anvilbak') ?: [];
        $this->assertCount(1, $backups);
        $kept = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keep-backup-'.bin2hex(random_bytes(6));
        mkdir($kept, 0700, true);
        copy($backups[0], $kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
        copy($keyPath, $kept.DIRECTORY_SEPARATOR.'backup.key');
        $this->beforeApplicationDestroyed(static function () use ($kept): void {
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.key');
            @rmdir($kept);
        });

        // From an export.
        [$exit, $output] = $this->runCommand('anvil:import', ['file' => $this->exportThenWipe()]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());

        // From the backup made before (the wipe makes an export too, so the first one goes).
        @unlink($this->dataDirectory().DIRECTORY_SEPARATOR.'exports'.DIRECTORY_SEPARATOR.'export.zip');
        $this->exportThenWipe();
        [$exit, $output] = $this->runCommand('anvil:backup:restore', [
            'file' => $kept.DIRECTORY_SEPARATOR.'backup.anvilbak',
            '--key-file' => $kept.DIRECTORY_SEPARATOR.'backup.key',
        ]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
    }

    /**
     * Keep 0.5's eight new tables, every one with rows (the household's
     * investments, their lots and sale pieces worked out, a price, a mapping),
     * and the two new columns set, come back from an export and from a backup
     * exactly as they were: the derived tables too, so a restore needs no
     * rebuild, and the ether's 18 decimal places to the last digit.
     */
    public function test_keep_0_5s_tables_and_columns_come_back_from_an_export_and_a_backup(): void
    {
        $this->buildTheHousehold();
        $ids = $this->addKeep05Rows();
        $rows = $this->snapshot();

        foreach (self::KEEP_0_5_TABLES as $table) {
            $this->assertNotEmpty($rows[$table], "{$table} has rows to carry");
        }

        $keyPath = app(KeySource::class)->defaultKeyFilePath();
        $this->assertTrue(BackupKeyFile::create($keyPath));
        [$exit, $output] = $this->runCommand('anvil:backup');
        $this->assertSame(0, $exit, $output);
        $backups = glob(dirname($keyPath).DIRECTORY_SEPARATOR.'backups'.DIRECTORY_SEPARATOR.'*.anvilbak') ?: [];
        $this->assertCount(1, $backups);
        $kept = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keep-backup-'.bin2hex(random_bytes(6));
        mkdir($kept, 0700, true);
        copy($backups[0], $kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
        copy($keyPath, $kept.DIRECTORY_SEPARATOR.'backup.key');
        $this->beforeApplicationDestroyed(static function () use ($kept): void {
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.key');
            @rmdir($kept);
        });

        $eth = fn (): array => DB::table('lots')->where('security_id', $ids['securities']['ETH'])->orderBy('id')->pluck('quantity_open')->map(static fn (mixed $q): string => (string) $q)->all();

        // From an export.
        [$exit, $output] = $this->runCommand('anvil:import', ['file' => $this->exportThenWipe()]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->assertSame(['0.651234567890123456', '0.001234567890123456'], $eth());
        [$exit, $output] = $this->runCommand('keep:lots:verify');
        $this->assertSame(0, $exit, $output);

        // From the backup made before (the wipe makes an export too, so the first one goes).
        @unlink($this->dataDirectory().DIRECTORY_SEPARATOR.'exports'.DIRECTORY_SEPARATOR.'export.zip');
        $this->exportThenWipe();
        [$exit, $output] = $this->runCommand('anvil:backup:restore', [
            'file' => $kept.DIRECTORY_SEPARATOR.'backup.anvilbak',
            '--key-file' => $kept.DIRECTORY_SEPARATOR.'backup.key',
        ]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->assertSame(['0.651234567890123456', '0.001234567890123456'], $eth());
        $this->assertSame(['activity', 2], [DB::table('imports')->where('file_name', 'brokerage-activity.csv')->value('kind'), DB::table('investment_activities')->whereNotNull('import_id')->count()]);

        // The lots restored are the ones a replay works out again: nothing to rebuild (keep:lots:verify, plan step 13).
        $this->assertCount(26, app(Lots::class)->replay()->lots);
        [$exit, $output] = $this->runCommand('keep:lots:verify');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Lots: 26 stored, 26 worked out again; the same.', $output);
    }

    /**
     * Keep 0.4, step 10, as 0.6's vault keeps them: the fixture's three
     * receipts are attached (encrypted), an export and a backup are made, the
     * install is wiped and its data folder's files deleted, and each comes
     * back byte for byte as it was stored (encrypted, under its encrypted
     * SHA-256), under its rows, and opens to its plain SHA-256.
     */
    public function test_attached_files_come_back_byte_for_byte_from_an_export_and_a_backup(): void
    {
        $this->buildTheHousehold();
        $this->dropTheTransfers();
        $files = $this->attachTheThreeReceipts(Transaction::query()->where('payee', 'Costco')->orderBy('id')->firstOrFail());
        $stored = [];

        foreach (['jpeg', 'png', 'pdf'] as $kind) {
            $path = $this->storedPath($files[$kind]->sha256);
            $stored[basename($path)] = (string) file_get_contents($path);
        }

        $this->assertCount(3, $stored);
        $this->assertSame($files['given']['pdf'], $this->storedBytes($files['pdf']->sha256));
        $this->assertSame([], AttachmentService::store()->hashes(), 'nothing in the clear');
        $rows = $this->snapshot();

        $keyPath = app(KeySource::class)->defaultKeyFilePath();
        $this->assertTrue(BackupKeyFile::create($keyPath));
        [$exit, $output] = $this->runCommand('anvil:backup');
        $this->assertSame(0, $exit, $output);
        $backups = glob(dirname($keyPath).DIRECTORY_SEPARATOR.'backups'.DIRECTORY_SEPARATOR.'*.anvilbak') ?: [];
        $this->assertCount(1, $backups);
        $kept = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keep-backup-'.bin2hex(random_bytes(6));
        mkdir($kept, 0700, true);
        copy($backups[0], $kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
        copy($keyPath, $kept.DIRECTORY_SEPARATOR.'backup.key');
        $this->beforeApplicationDestroyed(static function () use ($kept): void {
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.key');
            @rmdir($kept);
        });

        $wipeTheFiles = function () use ($stored): void {
            foreach (array_keys($stored) as $hash) {
                Vault::store()->delete($hash);
            }

            $this->assertSame([], Vault::store()->hashes());
        };

        $theyAreBack = function () use ($rows, $stored, $files): void {
            $this->assertSame($rows, $this->snapshot());
            $this->assertEqualsCanonicalizing(array_keys($stored), Vault::store()->hashes());

            foreach ($stored as $hash => $bytes) {
                $this->assertSame($bytes, file_get_contents(Vault::store()->path($hash)), "{$hash} came back as it was stored");
            }

            foreach (['jpeg', 'png', 'pdf'] as $kind) {
                $this->assertSame($files[$kind]->sha256, hash('sha256', $this->storedBytes($files[$kind]->sha256)));
            }

            $response = $this->get(route('transactions.attachments.show', [$files['transaction']->id, $files['pdf']->id]))->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');
            $this->assertSame($files['given']['pdf'], $response->streamedContent());
        };

        // From an export.
        $export = $this->exportThenWipe();
        $wipeTheFiles();
        [$exit, $output] = $this->runCommand('anvil:import', ['file' => $export]);
        $this->assertSame(0, $exit, $output);
        $theyAreBack();

        // From the backup made before.
        @unlink($this->dataDirectory().DIRECTORY_SEPARATOR.'exports'.DIRECTORY_SEPARATOR.'export.zip');
        $this->exportThenWipe();
        $wipeTheFiles();
        [$exit, $output] = $this->runCommand('anvil:backup:restore', [
            'file' => $kept.DIRECTORY_SEPARATOR.'backup.anvilbak',
            '--key-file' => $kept.DIRECTORY_SEPARATOR.'backup.key',
        ]);
        $this->assertSame(0, $exit, $output);
        $theyAreBack();
    }

    /**
     * A row in each of Keep 0.4's tables, and the new columns of categories,
     * accounts, recurring items and their occurrences set, on the household.
     */
    /**
     * Keep 0.6's six new tables (step 5: tags, payments and withholding,
     * hand-typed items), every one with rows, and the two new columns set,
     * come back from an export and from a backup exactly as they were.
     */
    public function test_keep_0_6s_tables_and_columns_come_back_from_an_export_and_a_backup(): void
    {
        $this->buildTheHousehold();
        $this->addKeep06Rows();
        $rows = $this->snapshot();

        foreach (self::KEEP_0_6_TABLES as $table) {
            $this->assertNotEmpty($rows[$table], "{$table} has rows to carry");
        }

        $keyPath = app(KeySource::class)->defaultKeyFilePath();
        $this->assertTrue(BackupKeyFile::create($keyPath));
        [$exit, $output] = $this->runCommand('anvil:backup');
        $this->assertSame(0, $exit, $output);
        $backups = glob(dirname($keyPath).DIRECTORY_SEPARATOR.'backups'.DIRECTORY_SEPARATOR.'*.anvilbak') ?: [];
        $this->assertCount(1, $backups);
        $kept = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keep-backup-'.bin2hex(random_bytes(6));
        mkdir($kept, 0700, true);
        copy($backups[0], $kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
        copy($keyPath, $kept.DIRECTORY_SEPARATOR.'backup.key');
        $this->beforeApplicationDestroyed(static function () use ($kept): void {
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.key');
            @rmdir($kept);
        });

        // From an export.
        [$exit, $output] = $this->runCommand('anvil:import', ['file' => $this->exportThenWipe()]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());

        // From the backup made before (the wipe makes an export too, so the first one goes).
        @unlink($this->dataDirectory().DIRECTORY_SEPARATOR.'exports'.DIRECTORY_SEPARATOR.'export.zip');
        $this->exportThenWipe();
        [$exit, $output] = $this->runCommand('anvil:backup:restore', [
            'file' => $kept.DIRECTORY_SEPARATOR.'backup.anvilbak',
            '--key-file' => $kept.DIRECTORY_SEPARATOR.'backup.key',
        ]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
    }

    /**
     * Keep 0.6, step 8: payments, a target, a copied period waiting to be
     * recorded (no amount, no date paid: the step's migration), withholding
     * typed from a statement and a gift not in money, made through Keep's
     * own services, with their History, come back from an export exactly as
     * they were, and the Payments and Charitable pages read the same after.
     */
    public function test_step_8s_payments_targets_and_gifts_made_through_keep_come_back_from_an_export(): void
    {
        $this->buildTheHousehold();
        $checking = Account::query()->where('name', 'Everyday Checking')->sole();
        $paid = Transaction::query()->whereNull('transfer_peer_id')->where('account_id', $checking->id)->where('amount_minor', '<', 0)->orderBy('id')->first();
        $service = app(PaymentService::class);
        $service->record(['tax_year' => 2026, 'paid_to' => 'Federal', 'kind' => 'estimated', 'period' => 'Q4', 'due_on' => '2027-01-15', 'paid_on' => $paid->date->format('Y-m-d'), 'amount' => $paid->amount()->negated()], $paid);
        $service->record(['tax_year' => 2026, 'paid_to' => 'State', 'kind' => 'other', 'amount' => Money::of('210.00'), 'from_statement' => true, 'note' => 'Box 17']);
        $service->copyPeriods(2027);
        $service->setTarget(2026, 'Federal', Money::of('1750.00'), 'From my preparer');
        $giving = app(TagService::class)->add('Charitable giving', TagPurpose::Charitable);
        app(ManualItemService::class)->add(['tax_year' => 2026, 'tag' => $giving, 'date' => '2026-09-12', 'recipient' => 'Clothing Closet', 'description' => 'Two bags of clothing', 'amount' => Money::of('85.00')]);
        $this->assertSame(1, DB::table('tax_payments')->whereNull('amount_minor')->whereNull('paid_on')->count());
        $this->assertGreaterThanOrEqual(6, DB::table('activity_history')->where('action', 'like', 'tax_%')->count());

        $rows = $this->snapshot();
        $payments = $this->get(route('taxes.payments', ['year' => 2026]))->assertOk()->getContent();
        $waiting = $this->get(route('taxes.payments', ['year' => 2027]))->assertOk()->getContent();
        $charitable = $this->get(route('taxes.charitable', ['year' => 2026]))->assertOk()->getContent();

        [$exit, $output] = $this->runCommand('anvil:import', ['file' => $this->exportThenWipe()]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());

        $strip = static fn (string $html): string => (string) preg_replace('/name="_token" value="[^"]*"|<meta name="csrf-token" content="[^"]*"/', '', $html);
        $this->assertSame($strip($payments), $strip($this->get(route('taxes.payments', ['year' => 2026]))->assertOk()->getContent()));
        $this->assertSame($strip($waiting), $strip($this->get(route('taxes.payments', ['year' => 2027]))->assertOk()->getContent()));
        $this->assertSame($strip($charitable), $strip($this->get(route('taxes.charitable', ['year' => 2026]))->assertOk()->getContent()));
    }

    /**
     * Keep 0.6, step 5: a row in each new table and the two new columns set,
     * written straight to the tables, as addKeep04Rows() does.
     */
    private function addKeep06Rows(): void
    {
        $now = '2026-10-24 09:00:00';
        $checking = (int) Account::query()->where('name', 'Everyday Checking')->value('id');
        $plain = (int) Transaction::query()->whereNull('transfer_peer_id')->where('account_id', $checking)->where('amount_minor', '<', 0)->orderBy('id')->value('id');
        $other = (int) Transaction::query()->whereNull('transfer_peer_id')->where('id', '!=', $plain)->where('amount_minor', '<', 0)->orderBy('id')->value('id');
        $category = (int) DB::table('categories')->where('name', 'Groceries')->value('id');
        $splitOf = (int) Transaction::query()->whereNull('transfer_peer_id')->whereNotIn('id', [$plain, $other])->where('amount_minor', '<', -1000)->orderBy('id')->value('id');
        $amount = (int) DB::table('transactions')->where('id', $splitOf)->value('amount_minor');
        DB::table('transactions')->where('id', $splitOf)->update(['category_id' => null]);
        $line = DB::table('transaction_splits')->insertGetId(['transaction_id' => $splitOf, 'position' => 1, 'category_id' => $category, 'amount_minor' => $amount + 500, 'memo' => 'Most of it', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('transaction_splits')->insert(['transaction_id' => $splitOf, 'position' => 2, 'category_id' => null, 'amount_minor' => -500, 'memo' => null, 'created_at' => $now, 'updated_at' => $now]);
        $rule = DB::table('rules')->insertGetId(['name' => 'Pharmacy is medical', 'enabled' => true, 'position' => 1, 'match_field' => 'bank', 'match_op' => 'contains', 'match_text' => 'PHARMACY', 'account_id' => null, 'direction' => null, 'amount_min_minor' => null, 'amount_max_minor' => null, 'set_payee' => null, 'set_category_id' => null, 'set_transfer_account_id' => null, 'created_at' => $now, 'updated_at' => $now]);

        $medical = DB::table('tax_tags')->insertGetId(['name' => 'Medical and dental', 'purpose' => 'medical', 'note' => null, 'position' => 1, 'retired_at' => null, 'created_at' => $now, 'updated_at' => $now]);
        $giving = DB::table('tax_tags')->insertGetId(['name' => 'Charitable giving', 'purpose' => 'charitable', 'note' => 'Ask about the gala', 'position' => 2, 'retired_at' => '2026-10-20 08:00:00', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('tax_tag_links')->insert(['tax_tag_id' => $medical, 'transaction_id' => $plain, 'transaction_split_id' => null, 'set_by' => 'rule', 'rule_id' => $rule, 'category_id' => null, 'tax_year' => 2025, 'moved_reason' => 'Paid for December', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('tax_tag_links')->insert(['tax_tag_id' => $giving, 'transaction_id' => null, 'transaction_split_id' => $line, 'set_by' => 'category', 'rule_id' => null, 'category_id' => $category, 'tax_year' => null, 'moved_reason' => null, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('tax_tag_dismissals')->insert(['tax_tag_id' => $medical, 'transaction_id' => $other, 'transaction_split_id' => null, 'rule_id' => $rule, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('tax_payments')->insert(['tax_year' => 2026, 'paid_to' => 'Federal', 'kind' => 'estimated', 'period' => 'Fourth quarter', 'due_on' => '2027-01-15', 'paid_on' => '2027-01-14', 'amount_minor' => 50000, 'transaction_id' => $plain, 'transaction_split_id' => null, 'from_statement' => false, 'note' => null, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('tax_payments')->insert(['tax_year' => 2026, 'paid_to' => 'State', 'kind' => 'other', 'period' => null, 'due_on' => null, 'paid_on' => '2026-12-31', 'amount_minor' => 714492, 'transaction_id' => null, 'transaction_split_id' => $line, 'from_statement' => true, 'note' => 'From the wage statement', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('tax_targets')->insert(['tax_year' => 2026, 'paid_to' => 'Federal', 'amount_minor' => 160000, 'note' => 'From my preparer', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('tax_manual_items')->insert(['tax_year' => 2026, 'tax_tag_id' => $giving, 'date' => '2026-06-14', 'recipient' => 'Eastbay Thrift', 'description' => 'Two bags of clothing', 'amount_minor' => 8500, 'note' => null, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('categories')->where('id', $category)->update(['suggested_tax_tag_id' => $medical]);
        DB::table('rules')->where('id', $rule)->update(['tax_tag_id' => $medical]);
        DB::table('keep_settings')->insert(['name' => 'tax_starter_offered', 'value' => '1', 'created_at' => $now, 'updated_at' => $now]);

        // Steps 7 and 9: a document in the vault (through Keep, so encrypted, with its vault key and stored file), its links, a package made.
        $document = app(DocumentService::class)->add(['tax_year' => 2026, 'title' => 'Synthetic statement', 'kind' => 'letter', 'from' => null, 'received_on' => '2027-01-08', 'note' => null], 's.pdf', $this->receiptPdf('vault'));
        app(DocumentService::class)->link($document, [$plain], [$medical]);
        DB::table('tax_payments')->where('paid_to', 'State')->update(['tax_document_id' => $document->id]);
        DB::table('tax_manual_items')->update(['tax_document_id' => $document->id]);
        DB::table('tax_packages')->insert(['tax_year' => 2026, 'made_at' => $now, 'made_by' => null, 'manifest_sha256' => str_repeat('ef', 32), 'sections' => 'tags,charitable', 'with_documents' => false, 'contents' => '{}', 'created_at' => $now, 'updated_at' => $now]);
    }

    private function addKeep04Rows(): void
    {
        $now = '2026-10-24 09:00:00';
        $account = static fn (string $name): int => (int) Account::query()->where('name', $name)->value('id');
        $checking = $account('Everyday Checking');
        $savings = $account('Joint Savings');
        $visa = $account('Travel Rewards Visa');
        $transfer = (int) Transaction::query()->whereNotNull('transfer_peer_id')->orderBy('id')->value('id');
        $groceries = (int) DB::table('categories')->where('name', 'Groceries')->value('id');

        $goal = DB::table('goals')->insertGetId(['name' => 'San Diego trip', 'target_minor' => 150000, 'target_months' => null, 'target_date' => '2026-11-14', 'money' => 'earmark', 'account_id' => $savings, 'is_emergency' => false, 'starts_on' => '2026-06-04', 'status' => 'active', 'position' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('goals')->insert(['name' => 'Emergency fund', 'target_minor' => null, 'target_months' => 4, 'target_date' => null, 'money' => 'whole', 'account_id' => $account('Emergency Fund'), 'is_emergency' => true, 'starts_on' => '2026-10-24', 'status' => 'active', 'position' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('goal_entries')->insert(['goal_id' => $goal, 'date' => '2026-10-04', 'amount_minor' => 40000, 'memo' => 'October', 'transaction_id' => $transfer, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('goal_entries')->insert(['goal_id' => $goal, 'date' => '2026-10-05', 'amount_minor' => -500, 'memo' => null, 'transaction_id' => null, 'created_at' => $now, 'updated_at' => $now]);

        $terms = ['apr_milli' => 22990, 'interest_method' => 'daily', 'promo_apr_milli' => 0, 'promo_until' => '2027-03-31', 'rate_can_change' => true, 'minimum_rule' => 'percent', 'minimum_minor' => null, 'minimum_percent_milli' => 2000, 'minimum_floor_minor' => 3500, 'due_day' => 21];
        DB::table('debt_terms')->insert(['account_id' => $visa, ...$terms, 'created_at' => $now, 'updated_at' => $now]);
        $plan = DB::table('debt_plans')->insertGetId(['name' => 'Snowball from October 24', 'strategy' => 'snowball', 'extra_minor' => 20000, 'budget_minor' => 23500, 'starts_on' => '2026-10-24', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('debt_plan_debts')->insert(['debt_plan_id' => $plan, 'account_id' => $visa, 'position' => 1, 'start_balance_minor' => 128457, ...$terms, 'created_at' => $now, 'updated_at' => $now]);

        DB::table('planned_items')->insert(['date' => '2026-11-18', 'account_id' => $checking, 'amount_minor' => -21200, 'name' => 'Car registration', 'category_id' => null, 'transfer_account_id' => null, 'transaction_id' => null, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('planned_items')->insert(['date' => '2026-10-04', 'account_id' => $checking, 'amount_minor' => -40000, 'name' => 'To savings', 'category_id' => null, 'transfer_account_id' => $savings, 'transaction_id' => $transfer, 'created_at' => $now, 'updated_at' => $now]);

        DB::table('attachments')->insert(['transaction_id' => $transfer, 'original_name' => 'receipt.pdf', 'media_type' => 'application/pdf', 'size_bytes' => 1234, 'sha256' => str_repeat('ab', 32), 'added_by' => null, 'created_at' => $now, 'updated_at' => $now]);

        DB::table('categories')->where('id', $groceries)->update(['essential' => true]);
        DB::table('accounts')->where('id', $account('Wallet cash'))->update(['in_cash_flow' => true, 'cushion_minor' => 2500, 'low_balance_warning' => true]);
        DB::table('accounts')->where('id', $savings)->update(['in_cash_flow' => false]);

        $item = DB::table('recurring_items')->insertGetId(['name' => 'Riverside Piano Studio', 'kind' => 'bill', 'payee' => 'Riverside Piano Studio', 'account_id' => $checking, 'category_id' => null, 'transfer_account_id' => null, 'rhythm' => 'monthly', 'month_days' => null, 'amount_minor' => -12000, 'about' => false, 'next_date' => '2026-11-19', 'status' => 'active', 'cancelled_on' => null, 'review' => false, 'added' => 'by_hand', 'anchor_day' => 19, 'ends_on' => '2026-12-31', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('recurring_occurrences')->insert(['recurring_item_id' => $item, 'due_date' => '2026-11-19', 'transaction_id' => null, 'skipped_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    }

    /**
     * The household's investments (tests/Support/HouseholdInvest) in Keep 0.5's
     * tables, with their lots and sale pieces worked out, one price, one
     * mapping, and each new column set: a trade leg marked on a transaction
     * that its activity names.
     *
     * @return array{accounts: array<string, int>, securities: array<string, int>, activities: array<string, int>}
     */
    private function addKeep05Rows(): array
    {
        $now = '2026-10-24 09:00:00';
        $ids = InvestFixture::insert();
        app(Lots::class)->rebuild();

        DB::table('security_prices')->insert(['security_id' => $ids['securities']['ETH'], 'date' => '2026-10-31', 'price' => '2712.987654321000', 'source' => 'price_csv', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('investment_mappings')->insert(['account_id' => $ids['accounts']['brk'], 'columns_key' => str_repeat('cd', 32), 'columns' => '["Trade Date","Action","Symbol"]', 'actions' => '{"Buy":"buy","Reinvestment":"reinvested_dividend"}', 'sign_rule' => 'by_action', 'date_format' => 'Y-m-d', 'created_at' => $now, 'updated_at' => $now]);

        // The QRTZ buy of October 13, 2026: its cash row, named by the activity and marked as a trade leg.
        $cash = DB::table('transactions')->insertGetId(['account_id' => $ids['accounts']['brk'], 'date' => '2026-10-13', 'amount_minor' => -31195, 'payee' => 'Buy QRTZ', 'source' => 'typed', 'investment_activity_id' => $ids['activities']['a36'], 'created_at' => $now, 'updated_at' => $now]);
        DB::table('investment_activities')->where('id', $ids['activities']['a36'])->update(['transaction_id' => $cash]);

        // An activity file recorded as an import (December 14, the follow-up to step 10), its kind and the activities it added.
        $file = DB::table('imports')->insertGetId(['kind' => 'activity', 'file_name' => 'brokerage-activity.csv', 'file_hash' => str_repeat('ab', 32), 'file_size' => 1234, 'format' => 'csv', 'account_id' => $ids['accounts']['brk'], 'row_count' => 20, 'added_count' => 2, 'imported_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('investment_activities')->whereIn('id', [$ids['activities']['a36'], $ids['activities']['a22']])->update(['import_id' => $file, 'import_line' => 21]);

        return $ids;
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
