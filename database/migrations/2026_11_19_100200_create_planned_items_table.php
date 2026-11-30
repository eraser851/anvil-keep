<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One-time expected items for cash flow (Keep 0.4, plan decision X9): a
 * date, an account, an amount in or out (signed: minus is money out), a
 * name, and optionally a category or, for a transfer, the other account.
 * Linking the transaction that paid it marks it done, and a done item leaves
 * the projection. The projection itself is worked out each time and never
 * stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planned_items', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('name', 100);
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            // For a transfer: the other account.
            $table->foreignId('transfer_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            // The transaction that paid it: done.
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planned_items');
    }
};
