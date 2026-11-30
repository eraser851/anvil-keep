<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Savings goals and the emergency fund (Keep 0.4, plan decisions X2 to X4).
 *
 * - goals: a name, a target amount (or, for the emergency fund only, a number
 *   of months of essential spending), an optional target date, and where its
 *   money is: a whole account (the goal's saved amount is the account's
 *   balance), earmarks inside an account, or recorded by hand with no account.
 *   active, reached or archived; "reached" is only ever set by a person.
 * - goal_entries: the dated amounts that make up an earmarked or by-hand
 *   goal's saved amount, plus to set money aside and minus to take it back,
 *   optionally naming the transfer that moved it.
 *
 * What a goal needs each month, its pace and the gauge are worked out from
 * these rows each time; nothing worked out is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goals', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // The amount to save. Empty for an emergency fund whose target is a number of months.
            $table->bigInteger('target_minor')->nullable();
            // The emergency fund only: the target as months of essential spending.
            $table->unsignedTinyInteger('target_months')->nullable();
            $table->date('target_date')->nullable();
            // whole, earmark or by_hand.
            $table->string('money', 10);
            // The account for whole and earmark; empty for by_hand.
            $table->foreignId('account_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_emergency')->default(false);
            $table->date('starts_on');
            // active, reached or archived.
            $table->string('status', 10)->default('active');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('goal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goal_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            // Signed: plus sets money aside, minus takes it back.
            $table->bigInteger('amount_minor');
            $table->string('memo', 255)->nullable();
            // The transfer that moved the money, when one is named.
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['goal_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goal_entries');
        Schema::dropIfExists('goals');
    }
};
