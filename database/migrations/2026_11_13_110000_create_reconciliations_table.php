<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Keep 0.3, reconciliation (KEEP_0.3_PLAN.md, scope B, plan decision W6):
 *
 * - reconciliations: one account's statement, checked against Keep to the
 *   cent. Its end date and closing balance as the statement prints them
 *   (a card's amount owed stored as Keep's minus); open while you tick, and
 *   finished only at a difference of exactly zero. When a reconciled
 *   transaction's amount, date or account changes, or it is deleted, the
 *   statement is marked "changed since" (changed_at, with the transaction
 *   that changed; that one may have been deleted since, so it is a plain id).
 *   Who started and finished it is in the activity history.
 * - transactions.reconciliation_id and transactions.reconciled_on: the
 *   statement a transaction is ticked on, and once that statement is
 *   finished, its end date. A tick in an unfinished reconciliation has the
 *   id and no date yet.
 *
 * New tables and empty columns only, so no data can be lost. One unfinished
 * reconciliation per account is a rule of the application code (tested),
 * as Keep keeps its invariants in code, the same on every engine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->date('statement_date');
            $table->bigInteger('closing_balance_minor');
            // open or finished.
            $table->string('state', 8);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->unsignedBigInteger('changed_transaction_id')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'statement_date']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('reconciliation_id')->nullable()->constrained()->nullOnDelete();
            $table->date('reconciled_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reconciliation_id');
            $table->dropColumn('reconciled_on');
        });

        Schema::dropIfExists('reconciliations');
    }
};
