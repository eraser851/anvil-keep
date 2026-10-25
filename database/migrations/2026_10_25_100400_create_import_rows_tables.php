<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What happened to every row of an imported file, the saved CSV columns per
 * account (mockup question KM8), and the imported rows you deleted, which a
 * later import shows as possible duplicates instead of bringing them back
 * silently (mockup question KM15).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('remembered_deletions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->bigInteger('amount_minor');
            $table->text('bank_text')->nullable();
            $table->string('fitid', 255)->nullable();
            $table->foreignId('import_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('import_line')->nullable();
            $table->dateTime('deleted_at');
            $table->timestamps();

            $table->index(['account_id', 'fitid']);
            $table->index(['account_id', 'date', 'amount_minor']);
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_statement_id')->nullable()->constrained()->cascadeOnDelete();
            // The row of the file: the line of a CSV file (the column names are
            // line 1), or the position of an OFX transaction, from 1.
            $table->unsignedInteger('line');
            // added, duplicate_skipped, duplicate_kept, already_in_keep,
            // unreadable, before_opening or account_skipped (App\Imports\RowStatus).
            $table->string('status', 20);
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date')->nullable();
            $table->bigInteger('amount_minor')->nullable();
            $table->text('bank_text')->nullable();
            $table->text('memo')->nullable();
            $table->string('fitid', 255)->nullable();
            // The row as the file had it, for "what the file says".
            $table->text('raw')->nullable();
            // Why it was not read, or why it is a possible duplicate.
            $table->text('reason')->nullable();
            // What a possible duplicate matched: a transaction, a remembered
            // deletion, or an earlier row of the same file.
            $table->string('duplicate_of', 12)->nullable();
            $table->foreignId('duplicate_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
            $table->foreignId('duplicate_deletion_id')->nullable()->constrained('remembered_deletions')->nullOnDelete();
            $table->unsignedInteger('duplicate_line')->nullable();
            // The transaction the row became, while it exists.
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['import_id', 'line']);
            $table->index('transaction_id');
        });

        Schema::create('csv_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained()->cascadeOnDelete();
            // SHA-256 of the file's column names, to tell when a file's columns change.
            $table->char('columns_key', 64);
            // The column names, as JSON.
            $table->text('columns');
            // Which column holds what, and the formats, as JSON.
            $table->text('mapping');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('csv_mappings');
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('remembered_deletions');
    }
};
