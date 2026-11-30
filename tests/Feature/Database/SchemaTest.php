<?php

namespace Tests\Feature\Database;

use Anvil\Core\SchemaFingerprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep's tables on whichever engine the suite runs on: the same layout as
 * database/schema-fingerprint.json everywhere, written by migrations that use
 * the schema builder only. The fingerprint and its command are the shared
 * platform's (packages/core and packages/platform, plan decision K1).
 */
class SchemaTest extends TestCase
{
    use RunsOnEngines;

    public function test_a_fresh_migrate_matches_the_committed_fingerprint(): void
    {
        $expected = SchemaFingerprint::parseFile((string) file_get_contents(database_path('schema-fingerprint.json')));
        $live = SchemaFingerprint::describe(DB::connection());

        $this->assertSame([], SchemaFingerprint::diff($expected['description'], $live), "The {$this->engine()} schema differs from database/schema-fingerprint.json.");
        $this->assertSame($expected['fingerprint'], SchemaFingerprint::hash($live));
    }

    public function test_the_committed_file_is_what_write_produces(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keep-fingerprint-'.bin2hex(random_bytes(6)).'.json';

        try {
            $output = new BufferedOutput;
            $this->assertSame(0, Artisan::call('anvil:schema:fingerprint', ['--write' => true, '--file' => $path], $output), $output->fetch());
            $this->assertSame(
                file_get_contents(database_path('schema-fingerprint.json')),
                file_get_contents($path),
                'database/schema-fingerprint.json is out of date. Rewrite it with: php artisan anvil:schema:fingerprint --write',
            );
        } finally {
            @unlink($path);
        }
    }

    public function test_check_passes_and_names_a_change_when_there_is_one(): void
    {
        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('anvil:schema:fingerprint', ['--check' => true], $output));
        $this->assertStringContainsString('Schema matches database/schema-fingerprint.json', $output->fetch());

        Schema::table('accounts', fn ($table) => $table->string('nickname')->nullable());

        $output = new BufferedOutput;
        $this->assertSame(1, Artisan::call('anvil:schema:fingerprint', ['--check' => true], $output));
        $this->assertStringContainsString('+ column accounts.nickname: in the database', $output->fetch());
    }

    public function test_keeps_tables_are_there(): void
    {
        foreach (['anvil_schema_fingerprint', 'accounts', 'account_ofx_ids', 'category_groups', 'categories', 'transactions', 'imports', 'import_statements', 'import_rows', 'csv_mappings', 'remembered_deletions', 'activity_history', 'keep_settings', 'rules', 'transaction_splits', 'budget_amounts', 'budget_rollovers', 'budget_moves', 'recurring_items', 'recurring_occurrences', 'recurring_dismissals', 'sample_rows', 'reconciliations', 'goals', 'goal_entries', 'debt_terms', 'debt_plans', 'debt_plan_debts', 'planned_items', 'attachments'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} is missing on {$this->engine()}.");
        }
    }

    /** Keep 0.3 (W6): the statements reconciled, and each transaction's mark. */
    public function test_reconciliations_and_the_reconciled_mark_are_there(): void
    {
        foreach (['account_id', 'statement_date', 'closing_balance_minor', 'state', 'started_at', 'finished_at', 'changed_at', 'changed_transaction_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('reconciliations', $column), "reconciliations.{$column} is missing on {$this->engine()}.");
        }

        $this->assertTrue(Schema::hasColumn('transactions', 'reconciliation_id'));
        $this->assertTrue(Schema::hasColumn('transactions', 'reconciled_on'));
    }

    /** Keep 0.4 (plan section I): the seven new tables' columns and the four changed tables' new ones. */
    public function test_keep_0_4s_tables_and_columns_are_there(): void
    {
        $columns = [
            'goals' => ['name', 'target_minor', 'target_months', 'target_date', 'money', 'account_id', 'is_emergency', 'starts_on', 'status', 'position'],
            'goal_entries' => ['goal_id', 'date', 'amount_minor', 'memo', 'transaction_id'],
            'debt_terms' => ['account_id', 'apr_milli', 'interest_method', 'promo_apr_milli', 'promo_until', 'rate_can_change', 'minimum_rule', 'minimum_minor', 'minimum_percent_milli', 'minimum_floor_minor', 'due_day'],
            'debt_plans' => ['name', 'strategy', 'extra_minor', 'budget_minor', 'starts_on', 'status'],
            'debt_plan_debts' => ['debt_plan_id', 'account_id', 'position', 'start_balance_minor', 'apr_milli', 'interest_method', 'promo_apr_milli', 'promo_until', 'rate_can_change', 'minimum_rule', 'minimum_minor', 'minimum_percent_milli', 'minimum_floor_minor', 'due_day'],
            'planned_items' => ['date', 'account_id', 'amount_minor', 'name', 'category_id', 'transfer_account_id', 'transaction_id'],
            'attachments' => ['transaction_id', 'original_name', 'media_type', 'size_bytes', 'sha256', 'added_by'],
            'categories' => ['essential'],
            'accounts' => ['in_cash_flow', 'cushion_minor', 'low_balance_warning'],
            'recurring_items' => ['ends_on'],
            'recurring_occurrences' => ['skipped_at'],
        ];

        foreach ($columns as $table => $names) {
            foreach ($names as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} is missing on {$this->engine()}.");
            }
        }

        // Rates are whole thousandths of a percent, never a decimal column.
        $description = SchemaFingerprint::describe(DB::connection());
        foreach ($description['tables'] as $table) {
            foreach ($table['columns'] as $column) {
                if (str_ends_with($column['name'], '_milli')) {
                    $this->assertSame('integer', $column['type'], "{$table['name']}.{$column['name']} must hold whole thousandths of a percent.");
                }
            }
        }
    }

    public function test_money_columns_hold_whole_cents_and_no_float_column_exists(): void
    {
        $description = SchemaFingerprint::describe(DB::connection());

        foreach ($description['tables'] as $table) {
            foreach ($table['columns'] as $column) {
                $this->assertNotSame('float', $column['type'], "{$table['name']}.{$column['name']} is a float column.");

                if (str_ends_with($column['name'], '_minor')) {
                    $this->assertSame('integer', $column['type'], "{$table['name']}.{$column['name']} must hold whole cents.");
                }
            }
        }
    }

    public function test_migrations_use_the_schema_builder_only(): void
    {
        foreach (glob(database_path('migrations/*.php')) ?: [] as $file) {
            $code = (string) file_get_contents($file);

            $this->assertDoesNotMatchRegularExpression('/(::|->)\s*(statement|unprepared|raw|selectRaw|insert)\s*\(/i', $code, basename($file).' runs SQL or writes rows. Migrations describe tables only.');
            $this->assertDoesNotMatchRegularExpression('/getDriverName\s*\(|DB_CONNECTION|config\(\s*[\'"]database\.default/', $code, basename($file).' behaves differently per database engine.');
            $this->assertDoesNotMatchRegularExpression('/->\s*(float|double|decimal|unsignedDecimal)\s*\(/', $code, basename($file).' declares a decimal or float column; money is whole cents in a bigInteger.');
        }
    }
}
