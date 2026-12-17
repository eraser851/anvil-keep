<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Estimated payments and withholding as paid (Keep 0.6, KEEP_0.6_PLAN.md,
 * section C and section I item 6; decisions Z11 and Z12). Records only,
 * never what is owed. Made in 0.6's step 5 with the tags' tables; the screens
 * that use them come in step 8.
 *
 * - tax_payments: one payment, or withholding typed from a year-end
 *   statement (from_statement). Its tax year is its own field, chosen, not
 *   taken from the date: a January payment for the year before counts in
 *   the year before. Who it was paid to (Federal, State, Other, or what the
 *   person types), the kind (estimated, extension or other), the period label
 *   and an optional due date the person types (Keep holds no calendar of due
 *   dates), the date paid, the amount in whole cents, and optionally the
 *   bank transaction or split line that paid it.
 * - tax_targets: an optional target the person types, per year and payee
 *   ("Federal: $1,600.00, from my preparer"). Keep never suggests one.
 *
 * The link to a document in the vault is added with the vault (step 7),
 * which makes the documents' table; nothing here points at it yet. Money is
 * whole cents; nothing is engine-specific.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('tax_year');
            $table->string('paid_to', 50);
            // estimated, extension or other.
            $table->string('kind', 20);
            $table->string('period', 100)->nullable();
            $table->date('due_on')->nullable();
            $table->date('paid_on');
            // A plus amount: what was paid (or withheld, from a statement).
            $table->bigInteger('amount_minor');
            // The bank transaction (or its split line) that paid it, if linked. Deleting it unlinks the payment.
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('transaction_split_id')->nullable()->constrained('transaction_splits')->nullOnDelete();
            // Typed from a year-end wage or tax statement ("from the statement").
            $table->boolean('from_statement')->default(false);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['tax_year', 'paid_to']);
            $table->index('transaction_id');
        });

        Schema::create('tax_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('tax_year');
            $table->string('paid_to', 50);
            $table->bigInteger('amount_minor');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['tax_year', 'paid_to']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_targets');
        Schema::dropIfExists('tax_payments');
    }
};
