<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Keep 0.7 (KEEP_0.7_PLAN.md, section B, decision H6): whose an account is.
 * Null is Shared, which every existing account is until someone says
 * otherwise; otherwise the one person whose account it is.
 *
 * The person is a user's id, not a foreign key, as in activity_history and
 * the other tables that name a person: nobody is ever deleted, and SQLite
 * would have to rebuild the accounts table to add one.
 *
 * Nothing is removed, so no data can be lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->unsignedBigInteger('owner_user_id')->nullable();

            $table->index('owner_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropIndex(['owner_user_id']);
            $table->dropColumn('owner_user_id');
        });
    }
};
