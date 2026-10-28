<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Recurring bills, subscriptions and income (Keep 0.2, plan decisions V8 to
 * V10).
 *
 * - recurring_items: what you confirmed from detection's proposals, or added
 *   by hand: its payee, account and category, its rhythm and expected amount,
 *   and the next date. A transfer item (a card's autopay, a loan payment)
 *   names the other account and is never counted as spending.
 * - recurring_occurrences: an expected date and the transaction that paid it.
 * - recurring_dismissals: proposals you dismissed, so they aren't offered again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_items', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // bill, subscription or income.
            $table->string('kind', 12);
            // The payee it is paid to (or by), as Keep compares payees: the name
            // you gave, or the bank's text tidied.
            $table->string('payee', 255);
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            // For a transfer: the account the money goes to.
            $table->foreignId('transfer_account_id')->nullable()->constrained('accounts')->cascadeOnDelete();
            // weekly, every-two-weeks, twice-a-month, monthly, quarterly or yearly.
            $table->string('rhythm', 16);
            // For twice a month: its two days, such as "15,31" (31: the month's last day).
            $table->string('month_days', 10)->nullable();
            // Signed: minus is money out. "about" when the amount varies.
            $table->bigInteger('amount_minor');
            $table->boolean('about')->default(false);
            $table->date('next_date')->nullable();
            // active or cancelled.
            $table->string('status', 10)->default('active');
            $table->date('cancelled_on')->nullable();
            // Your own "Review" flag (subscriptions).
            $table->boolean('review')->default(false);
            // confirmed (from a proposal) or by_hand.
            $table->string('added', 10);
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('recurring_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recurring_item_id')->constrained()->cascadeOnDelete();
            $table->date('due_date');
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['recurring_item_id', 'due_date']);
            $table->index('transaction_id');
        });

        Schema::create('recurring_dismissals', function (Blueprint $table) {
            $table->id();
            $table->string('payee', 255);
            // in or out.
            $table->string('direction', 3);
            $table->string('rhythm', 16)->nullable();
            $table->dateTime('dismissed_at');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->unique(['payee', 'direction']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_dismissals');
        Schema::dropIfExists('recurring_occurrences');
        Schema::dropIfExists('recurring_items');
    }
};
