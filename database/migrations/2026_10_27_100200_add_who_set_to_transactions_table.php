<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Who set a transaction's payee and category (Keep 0.2, plan decision V6:
 * "your own choices always win"): "bank" (the bank's text as it came),
 * "tidy" (Keep's tidy name of it), "rule" (a rule, named in the *_rule_id
 * column) or "you". A rule never changes what you set.
 *
 * The columns are empty on transactions from before 0.2; App\Models\Transaction
 * works out who set them from the payee and the bank's text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('payee_source', 5)->nullable();
            $table->string('category_source', 5)->nullable();
            $table->foreignId('payee_rule_id')->nullable()->constrained('rules')->nullOnDelete();
            $table->foreignId('category_rule_id')->nullable()->constrained('rules')->nullOnDelete();
            // The rule that marked it as a transfer, if one did.
            $table->foreignId('transfer_rule_id')->nullable()->constrained('rules')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transfer_rule_id');
            $table->dropConstrainedForeignId('category_rule_id');
            $table->dropConstrainedForeignId('payee_rule_id');
            $table->dropColumn(['payee_source', 'category_source']);
        });
    }
};
