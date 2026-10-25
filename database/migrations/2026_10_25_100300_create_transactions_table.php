<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Transactions (plan item 5): simple signed amounts per account, not
 * double-entry (plan decision K3). A plus amount is money in, a minus amount
 * money out. A transfer between two of your own accounts is a linked pair:
 * each side names the other in transfer_peer_id.
 *
 * Transactions can be edited and deleted; every change is kept in
 * activity_history (plan decision K4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->bigInteger('amount_minor');
            // The payee as shown: the bank's text, or a name you gave it (mockup question KM19).
            $table->string('payee', 255);
            // The bank's own description, as the file gave it, kept so a renamed
            // payee never hides a duplicate (mockup question KM10). Empty for a
            // transaction typed by hand.
            $table->text('bank_text')->nullable();
            $table->text('memo')->nullable();
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            // The other side of a transfer. Transfers take no category.
            $table->foreignId('transfer_peer_id')->nullable()->unique()->constrained('transactions')->nullOnDelete();
            // typed (by hand), import (from a file) or other_side (added by Keep
            // as the other side of a transfer you marked).
            $table->string('source', 12);
            $table->foreignId('import_id')->nullable()->constrained()->restrictOnDelete();
            // The row of the file it came from (the line of a CSV file, the
            // position of an OFX transaction).
            $table->unsignedInteger('import_line')->nullable();
            // The bank's id for the transaction (OFX FITID).
            $table->string('fitid', 255)->nullable();
            $table->timestamps();

            $table->index(['account_id', 'date']);
            $table->index('date');
            $table->index('import_id');
            $table->unique(['account_id', 'fitid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
