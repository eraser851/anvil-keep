<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Budgets (Keep 0.2, plan decisions V1 to V3).
 *
 * - budget_amounts: an amount per category from a month on. A category's
 *   amount in a month is its latest amount set in or before that month, so a
 *   month you don't set copies the month before. $0.00 means no amount. A
 *   money-in category's amount is what you expect to come in.
 * - budget_rollovers: the categories whose leftover, or overspending, carries
 *   into the next month (off unless listed).
 * - budget_moves: money moved in envelope mode, from one category to another,
 *   or from "To assign" to a category (from_category_id empty) for one month.
 *
 * The household's budget type (amounts or envelopes) is in keep_settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_amounts', function (Blueprint $table) {
            $table->id();
            // The first month it applies to, "2026-10".
            $table->char('month', 7);
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('amount_minor');
            $table->timestamps();

            $table->unique(['month', 'category_id']);
            $table->index('category_id');
        });

        Schema::create('budget_rollovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('budget_moves', function (Blueprint $table) {
            $table->id();
            // The day of the move; it counts in that day's month.
            $table->date('date');
            // Empty: from the money still to assign.
            $table->foreignId('from_category_id')->nullable()->constrained('categories')->cascadeOnDelete();
            $table->foreignId('to_category_id')->constrained('categories')->cascadeOnDelete();
            // How much moved, a plus amount in whole cents.
            $table->bigInteger('amount_minor');
            $table->text('memo')->nullable();
            // Who moved it, kept as it was (not a foreign key), as the history does.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_moves');
        Schema::dropIfExists('budget_rollovers');
        Schema::dropIfExists('budget_amounts');
    }
};
