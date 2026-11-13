<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Keep 0.3, the fixes of part A (KEEP_0.3_PLAN.md), three new columns:
 *
 * - accounts.closed_on: the day an archived account closed (plan decision
 *   W3). An archived account counts in every total before that day and not
 *   from it. Empty for an account that is open, or that was archived with
 *   nothing in it (then the day it was archived counts).
 * - recurring_items.anchor_day: the day of the month a monthly, three-monthly
 *   or yearly item falls on (1 to 31). A short month uses its last day and
 *   the next month comes back to this day. Items from before are given the
 *   day of their next date.
 * - imports.pending_token: the name of the waiting file an import came from,
 *   unique, so a second submit of the same review can't import it twice.
 *
 * Nothing is removed, so no data can be lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->date('closed_on')->nullable();
        });

        Schema::table('recurring_items', function (Blueprint $table) {
            $table->unsignedTinyInteger('anchor_day')->nullable();
        });

        Schema::table('imports', function (Blueprint $table) {
            $table->char('pending_token', 32)->nullable();
            $table->unique('pending_token');
        });

        foreach (DB::table('recurring_items')->whereNotNull('next_date')->get(['id', 'next_date']) as $item) {
            DB::table('recurring_items')->where('id', $item->id)->update(['anchor_day' => (int) substr((string) $item->next_date, 8, 2)]);
        }
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->dropUnique(['pending_token']);
            $table->dropColumn('pending_token');
        });

        Schema::table('recurring_items', function (Blueprint $table) {
            $table->dropColumn('anchor_day');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('closed_on');
        });
    }
};
