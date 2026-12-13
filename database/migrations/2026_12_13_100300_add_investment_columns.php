<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Keep 0.5's new columns on existing tables (KEEP_0.5_PLAN.md, section K):
 *
 * - accounts.tax_advantaged: the tick that leaves an account's sales out of
 *   the capital-gains summary (decision Y2). On by default for retirement
 *   accounts and HSAs, which the account form sets; off for every existing
 *   account. (The four new kinds need no column change: kind is a string.)
 * - transactions.investment_activity_id: the mark on a trade leg, the cash
 *   of a buy, a sale, a reinvestment or cash in lieu, which the one summing
 *   function leaves out of spending and money in and out, as it does
 *   transfers (decision Y16). It is NOT a foreign key: the activity already
 *   points at its cash row (investment_activities.transaction_id), and two
 *   tables that point at each other cannot be exported or imported (the
 *   shared platform's table catalog refuses a circle). The investment code
 *   keeps the two in step.
 *
 * Nothing is removed, so no data can be lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('tax_advantaged')->default(false);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('investment_activity_id')->nullable();

            $table->index('investment_activity_id');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['investment_activity_id']);
            $table->dropColumn('investment_activity_id');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('tax_advantaged');
        });
    }
};
