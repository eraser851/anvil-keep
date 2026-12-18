<?php

namespace Tests\Feature\Database;

use Anvil\Core\SchemaFingerprint;
use Anvil\Platform\Transfer\TableCatalog;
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
        foreach (['anvil_schema_fingerprint', 'accounts', 'account_ofx_ids', 'category_groups', 'categories', 'transactions', 'imports', 'import_statements', 'import_rows', 'csv_mappings', 'remembered_deletions', 'activity_history', 'keep_settings', 'rules', 'transaction_splits', 'budget_amounts', 'budget_rollovers', 'budget_moves', 'recurring_items', 'recurring_occurrences', 'recurring_dismissals', 'sample_rows', 'reconciliations', 'goals', 'goal_entries', 'debt_terms', 'debt_plans', 'debt_plan_debts', 'planned_items', 'attachments', 'securities', 'security_prices', 'investment_activities', 'lot_picks', 'holding_methods', 'lots', 'sale_pieces', 'investment_mappings', 'tax_tags', 'tax_tag_links', 'tax_tag_dismissals', 'tax_payments', 'tax_targets', 'tax_manual_items'] as $table) {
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

    /** Keep 0.5 (plan section K): the eight new tables, the new columns (imports.kind from December 14), and their keys. */
    public function test_keep_0_5s_tables_columns_and_keys_are_there(): void
    {
        $columns = [
            'securities' => ['symbol', 'name', 'type', 'scale', 'retired_at'],
            'security_prices' => ['security_id', 'date', 'price', 'source'],
            'investment_activities' => ['account_id', 'security_id', 'kind', 'date', 'acquired_on', 'quantity', 'price', 'amount_minor', 'fee_minor', 'basis_minor', 'basis_unknown', 'ratio_new', 'ratio_old', 'other_account_id', 'peer_activity_id', 'other_security_id', 'other_quantity', 'fee_quantity', 'old_symbol', 'new_symbol', 'old_name', 'new_name', 'transaction_id', 'import_id', 'import_line', 'external_id', 'memo'],
            'lot_picks' => ['sale_activity_id', 'origin_activity_id', 'quantity'],
            'holding_methods' => ['account_id', 'security_id', 'method', 'fixed_at'],
            'lots' => ['account_id', 'security_id', 'origin_activity_id', 'acquired_on', 'quantity_original', 'quantity_open', 'basis_original_minor', 'basis_open_minor', 'basis_unknown'],
            'sale_pieces' => ['sale_activity_id', 'origin_activity_id', 'quantity', 'proceeds_minor', 'basis_minor', 'acquired_on', 'sold_on', 'term'],
            'investment_mappings' => ['account_id', 'columns_key', 'columns', 'actions', 'sign_rule', 'date_format'],
            'accounts' => ['tax_advantaged'],
            'transactions' => ['investment_activity_id'],
            // The follow-up to step 10 (December 14): an activity file is an import of its own kind.
            'imports' => ['kind'],
        ];

        foreach ($columns as $table => $names) {
            foreach ($names as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} is missing on {$this->engine()}.");
            }
        }

        $tables = [];
        foreach (SchemaFingerprint::describe(DB::connection())['tables'] as $table) {
            $tables[$table['name']] = $table;
        }
        $type = static fn (string $table, string $column): ?string => array_column($tables[$table]['columns'], 'type', 'name')[$column] ?? null;
        $keys = static fn (string $table): array => array_map(static fn (array $fk): string => implode(',', $fk['columns']).' > '.$fk['references']['table'].' '.$fk['on_delete'], $tables[$table]['foreign_keys']);

        // Quantities and prices are text in plain decimal form on every engine, never a number column (Y4).
        foreach (['security_prices.price', 'investment_activities.quantity', 'investment_activities.price', 'investment_activities.other_quantity', 'investment_activities.fee_quantity', 'lot_picks.quantity', 'lots.quantity_original', 'lots.quantity_open', 'sale_pieces.quantity'] as $column) {
            [$table, $name] = explode('.', $column);
            $this->assertSame('string', $type($table, $name), "{$column} must hold plain decimal text.");
        }

        $this->assertSame([['security_id', 'date']], $tables['security_prices']['unique']);
        $this->assertContains(['account_id', 'security_id'], $tables['holding_methods']['unique']);
        $this->assertEqualsCanonicalizing(
            ['account_id > accounts restrict', 'security_id > securities restrict', 'other_account_id > accounts restrict', 'peer_activity_id > investment_activities set null', 'other_security_id > securities restrict', 'transaction_id > transactions restrict', 'import_id > imports restrict'],
            $keys('investment_activities'),
        );
        $this->assertEqualsCanonicalizing(['sale_activity_id > investment_activities cascade', 'origin_activity_id > investment_activities cascade'], $keys('lot_picks'));
        $this->assertEqualsCanonicalizing(['sale_activity_id > investment_activities cascade', 'origin_activity_id > investment_activities cascade'], $keys('sale_pieces'));
        $this->assertContains('origin_activity_id > investment_activities cascade', $keys('lots'));
        $this->assertContains('security_id > securities cascade', $keys('security_prices'));

        // A trade leg's mark points back at its activity without a foreign key: two tables that point at each
        // other could not be exported or imported (the shared platform's table catalog refuses a circle).
        $this->assertNotContains('investment_activity_id > investment_activities restrict', $keys('transactions'));
        $this->assertSame([], array_filter($keys('transactions'), static fn (string $k): bool => str_starts_with($k, 'investment_activity_id')));
        $this->assertContains('investment_activities', TableCatalog::read(DB::connection())->names());
    }

    /**
     * Keep 0.6, step 5 (KEEP_0.6_PLAN.md section I): the tables tags,
     * payments and withholding, charitable and medical, and hand-typed items
     * need, the two new columns, and their keys (with the document a payment
     * or a gift names, from step 7).
     */
    public function test_keep_0_6s_tables_columns_and_keys_are_there(): void
    {
        $columns = [
            'tax_tags' => ['name', 'purpose', 'note', 'position', 'retired_at'],
            'tax_tag_links' => ['tax_tag_id', 'transaction_id', 'transaction_split_id', 'set_by', 'rule_id', 'category_id', 'tax_year', 'moved_reason'],
            'tax_tag_dismissals' => ['tax_tag_id', 'transaction_id', 'transaction_split_id', 'rule_id'],
            'tax_payments' => ['tax_year', 'paid_to', 'kind', 'period', 'due_on', 'paid_on', 'amount_minor', 'transaction_id', 'transaction_split_id', 'from_statement', 'note'],
            'tax_targets' => ['tax_year', 'paid_to', 'amount_minor', 'note'],
            'tax_manual_items' => ['tax_year', 'tax_tag_id', 'date', 'recipient', 'description', 'amount_minor', 'note'],
            'categories' => ['suggested_tax_tag_id'],
            'rules' => ['tax_tag_id'],
        ];

        foreach ($columns as $table => $names) {
            foreach ($names as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} is missing on {$this->engine()}.");
            }
        }

        $tables = [];
        foreach (SchemaFingerprint::describe(DB::connection())['tables'] as $table) {
            $tables[$table['name']] = $table;
        }
        $keys = static fn (string $table): array => array_map(static fn (array $fk): string => implode(',', $fk['columns']).' > '.$fk['references']['table'].' '.$fk['on_delete'], $tables[$table]['foreign_keys']);

        $this->assertEqualsCanonicalizing(
            ['tax_tag_id > tax_tags restrict', 'transaction_id > transactions cascade', 'transaction_split_id > transaction_splits cascade', 'rule_id > rules set null', 'category_id > categories set null'],
            $keys('tax_tag_links'),
        );
        $this->assertEqualsCanonicalizing([['tax_tag_id', 'transaction_id'], ['tax_tag_id', 'transaction_split_id']], $tables['tax_tag_links']['unique']);
        $this->assertEqualsCanonicalizing([['tax_tag_id', 'transaction_id'], ['tax_tag_id', 'transaction_split_id']], $tables['tax_tag_dismissals']['unique']);
        $this->assertEqualsCanonicalizing(['transaction_id > transactions set null', 'transaction_split_id > transaction_splits set null', 'tax_document_id > tax_documents set null'], $keys('tax_payments'));
        $this->assertSame([['tax_year', 'paid_to']], $tables['tax_targets']['unique']);
        $this->assertEqualsCanonicalizing(['tax_tag_id > tax_tags restrict', 'tax_document_id > tax_documents set null'], $keys('tax_manual_items'));
        $this->assertContains('suggested_tax_tag_id > tax_tags set null', $keys('categories'));
        $this->assertContains('tax_tag_id > tax_tags set null', $keys('rules'));

        foreach (['tax_tags', 'tax_tag_links', 'tax_tag_dismissals', 'tax_payments', 'tax_targets', 'tax_manual_items'] as $table) {
            $this->assertContains($table, TableCatalog::read(DB::connection())->names());
        }
    }

    /**
     * Keep 0.6, steps 7 and 9 (KEEP_0.6_PLAN.md sections B and F): the vault's
     * tables, the documents and their links, the attachments' stored file,
     * and the packages made, with their keys. A stored file is never deleted
     * while a document or an attachment names it (restrict); a document's
     * links go with it.
     */
    public function test_keep_0_6s_vault_document_and_package_tables_are_there(): void
    {
        $columns = [
            'vault_keys' => ['wrapped_key', 'wrapping', 'parameters', 'rewrapped_at'],
            'stored_files' => ['vault_key_id', 'encrypted_sha256', 'plain_sha256', 'plain_bytes', 'encrypted_bytes', 'wrapped_file_key', 'stream_header', 'cipher', 'chunk_bytes', 'encrypted_at'],
            'tax_documents' => ['tax_year', 'title', 'kind', 'from_name', 'received_on', 'note', 'stored_file_id', 'original_name', 'media_type', 'expected', 'added_by', 'removed_at'],
            'tax_document_links' => ['tax_document_id', 'transaction_id', 'transaction_split_id', 'tax_tag_id'],
            'tax_packages' => ['tax_year', 'made_at', 'made_by', 'manifest_sha256', 'sections', 'with_documents', 'contents'],
            'attachments' => ['stored_file_id'],
            'tax_payments' => ['tax_document_id'],
            'tax_manual_items' => ['tax_document_id'],
        ];

        foreach ($columns as $table => $names) {
            foreach ($names as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} is missing on {$this->engine()}.");
            }
        }

        $tables = [];
        foreach (SchemaFingerprint::describe(DB::connection())['tables'] as $table) {
            $tables[$table['name']] = $table;
        }
        $keys = static fn (string $table): array => array_map(static fn (array $fk): string => implode(',', $fk['columns']).' > '.$fk['references']['table'].' '.$fk['on_delete'], $tables[$table]['foreign_keys']);

        $this->assertSame(['vault_key_id > vault_keys restrict'], $keys('stored_files'));
        $this->assertEqualsCanonicalizing([['encrypted_sha256'], ['plain_sha256']], $tables['stored_files']['unique']);
        $this->assertSame(['stored_file_id > stored_files restrict'], $keys('tax_documents'));
        $this->assertContains('stored_file_id > stored_files restrict', $keys('attachments'));
        $this->assertEqualsCanonicalizing(
            ['tax_document_id > tax_documents cascade', 'transaction_id > transactions cascade', 'transaction_split_id > transaction_splits cascade', 'tax_tag_id > tax_tags cascade'],
            $keys('tax_document_links'),
        );
        $this->assertSame([], $keys('vault_keys'));
        $this->assertSame([], $keys('tax_packages'));

        foreach (['vault_keys', 'stored_files', 'tax_documents', 'tax_document_links', 'tax_packages'] as $table) {
            $this->assertContains($table, TableCatalog::read(DB::connection())->names());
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
