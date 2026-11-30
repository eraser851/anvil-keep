<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Keep 0.4's new columns on existing tables (KEEP_0.4_PLAN.md, section I):
 *
 * - categories.essential: counted in the emergency-fund gauge's essential
 *   spending (X4). Nothing is essential until a person marks it.
 * - accounts.in_cash_flow: in the cash-flow projection or not; empty means
 *   by the account's kind (checking and cash in, the others out) (X5).
 * - accounts.cushion_minor: the line the low-balance warning is drawn at,
 *   $0.00 unless set (X8).
 * - accounts.low_balance_warning: the warning switched on or off; empty
 *   means by kind (on for every account but cash, approved November 18).
 * - recurring_items.ends_on: no occurrences after this day (X9).
 * - recurring_occurrences.skipped_at: when a person skipped this one
 *   occurrence; a skipped occurrence is left out of cash flow (X9).
 *
 * Nothing is removed, so no data can be lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->boolean('essential')->default(false);
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('in_cash_flow')->nullable();
            $table->bigInteger('cushion_minor')->default(0);
            $table->boolean('low_balance_warning')->nullable();
        });

        Schema::table('recurring_items', function (Blueprint $table) {
            $table->date('ends_on')->nullable();
        });

        Schema::table('recurring_occurrences', function (Blueprint $table) {
            $table->timestamp('skipped_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recurring_occurrences', function (Blueprint $table) {
            $table->dropColumn('skipped_at');
        });

        Schema::table('recurring_items', function (Blueprint $table) {
            $table->dropColumn('ends_on');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['in_cash_flow', 'cushion_minor', 'low_balance_warning']);
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('essential');
        });
    }
};
