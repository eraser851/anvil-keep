<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Imports of statement files (plan decision K6): one row per file brought in,
 * and one "statement" per account the file held (an OFX or QFX file can hold
 * several; a CSV file holds one). The rows of the file are in import_rows.
 *
 * An import is never deleted. Undoing it removes the transactions it added and
 * marks it undone (mockup question KM13).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imports', function (Blueprint $table) {
            $table->id();
            $table->string('file_name', 255);
            // SHA-256 of the file's bytes, to say when the same file comes in twice.
            $table->char('file_hash', 64);
            $table->unsignedInteger('file_size');
            // csv, ofx or qfx.
            $table->string('format', 4);
            // For OFX and QFX: the version in the file, such as 102 or 220.
            $table->string('format_version', 10)->nullable();
            // For OFX and QFX: the institution's name as the file gives it.
            $table->string('institution', 100)->nullable();
            // The account a CSV file went into. An OFX file names its own accounts
            // (see import_statements), so this is empty for one.
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            // For CSV: the columns and formats used to read it, as JSON.
            $table->text('csv_mapping')->nullable();
            // What the import did. These are kept up to date when a skipped row
            // is kept after all, and when the import is undone.
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('added_count')->default(0);
            $table->unsignedInteger('duplicate_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('already_count')->default(0);
            $table->unsignedInteger('unreadable_count')->default(0);
            $table->unsignedInteger('before_opening_count')->default(0);
            $table->unsignedInteger('account_skipped_count')->default(0);
            // Who imported it, and who undid it: user ids kept as they were, not
            // foreign keys, so the record outlives the user.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->dateTime('imported_at');
            $table->dateTime('undone_at')->nullable();
            $table->unsignedBigInteger('undone_by')->nullable();
            $table->unsignedInteger('removed_count')->default(0);
            $table->timestamps();

            $table->index('file_hash');
            $table->index('imported_at');
        });

        Schema::create('import_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained()->cascadeOnDelete();
            // Order in the file, from 1.
            $table->unsignedInteger('position');
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            // How the account was found: csv (chosen with the file), remembered
            // (by the bank ids), chosen, new (added from the file) or skipped.
            $table->string('matched_by', 12);
            // For OFX and QFX: the bank ids of the account in the file.
            $table->char('account_key', 64)->nullable();
            $table->string('institution_id', 32)->nullable();
            $table->string('last_four', 4)->nullable();
            $table->string('statement_kind', 10)->nullable();
            $table->string('account_type', 20)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            // The balance the bank's file states, checked read-only (mockup question KM12).
            $table->bigInteger('ledger_balance_minor')->nullable();
            $table->date('ledger_date')->nullable();
            $table->timestamps();

            $table->index(['import_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_statements');
        Schema::dropIfExists('imports');
    }
};
