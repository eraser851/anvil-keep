<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Split transactions (Keep 0.2, plan decision V4): two or more lines, each
 * with a category (or none yet), a signed amount and an optional memo, that
 * add up exactly to the transaction. A split transaction has no category of
 * its own; Spending, the budget and Home count each line in its category
 * (App\Balances\Lines). A transfer is never split, and imports never split.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            // The order of the lines, from 1.
            $table->unsignedInteger('position');
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            // Signed, like the transaction: minus is money out.
            $table->bigInteger('amount_minor');
            $table->text('memo')->nullable();
            $table->timestamps();

            $table->index(['transaction_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_splits');
    }
};
