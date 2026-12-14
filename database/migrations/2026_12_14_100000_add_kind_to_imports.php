<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Keep 0.5, the follow-up to plan step 10 (an activity file undone as a
 * whole, plan section G): imports.kind says what a file brought in.
 *
 * - "statement": a bank or card statement (CSV, OFX, QFX, another app's
 *   file), as every import before 0.5. Its transactions point at it
 *   (transactions.import_id); Spending › Imports lists and undoes it.
 * - "activity": an investment account's activity file. Its activities point
 *   at it (investment_activities.import_id, made in step 5 and unused until
 *   now); Plan › Investments › Activity › Imports lists it and undoes it
 *   through the activity service.
 *
 * Every existing import is a statement, which the default says. Nothing is
 * removed, so no data can be lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->string('kind', 10)->default('statement');

            $table->index('kind');
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropColumn('kind');
        });
    }
};
