<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Rules that learn (Keep 0.2, plan decision V6): each a condition on the
 * bank's text or the tidy payee, and what it sets. Rules run in order
 * (position); for each action, the first rule that sets it wins. Nothing
 * becomes a rule until you say so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rules', function (Blueprint $table) {
            $table->id();
            // The order rules run in, from 1.
            $table->unsignedInteger('position');
            $table->string('name', 100);
            // A rule that is off keeps its place and sets nothing.
            $table->boolean('enabled')->default(true);
            // The condition: "bank" (the bank's text) or "payee" (its tidy name),
            // compared by "contains", "starts_with" or "is", ignoring case.
            $table->string('match_field', 5);
            $table->string('match_op', 12);
            $table->string('match_text', 255);
            // Optionally: one account, money in or out ("in", "out"), and an
            // amount or a range, as plus amounts in whole cents.
            $table->foreignId('account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('direction', 3)->nullable();
            $table->bigInteger('amount_min_minor')->nullable();
            $table->bigInteger('amount_max_minor')->nullable();
            // What it sets: the payee, the category, or a transfer to one of your accounts.
            $table->string('set_payee', 255)->nullable();
            $table->foreignId('set_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('set_transfer_account_id')->nullable()->constrained('accounts')->cascadeOnDelete();
            $table->timestamps();

            $table->index('position');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rules');
    }
};
