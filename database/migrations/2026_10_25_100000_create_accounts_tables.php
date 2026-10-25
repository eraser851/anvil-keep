<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Accounts (plan item 4) and the bank ids an OFX or QFX file is matched by
 * (mockup question KM11).
 *
 * Money is a whole number of the currency's smallest unit (cents for US
 * dollars), in columns that end in "_minor", so every engine stores and adds
 * it exactly. A balance that is owed, such as a credit card's, is a minus
 * amount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // checking, savings, credit, cash, loan or other (App\Accounts\AccountKind).
            $table->string('kind', 20);
            // The balance at the end of opening_date. Transactions after that day add to it.
            $table->bigInteger('opening_balance_minor')->default(0);
            $table->date('opening_date');
            $table->string('institution', 100)->nullable();
            // Only ever the last four digits: Keep never stores a full account number.
            $table->string('last_four', 4)->nullable();
            // Archived accounts keep their transactions and are left out of lists and totals.
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index('kind');
        });

        Schema::create('account_ofx_ids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            // SHA-256 of the institution id, the bank id and the bank's account
            // number from the file, so the full number is never stored.
            $table->char('account_key', 64)->unique();
            $table->string('institution_id', 32)->nullable();
            $table->string('institution_name', 100)->nullable();
            $table->string('last_four', 4)->nullable();
            // bank or card: which kind of statement the file held.
            $table->string('statement_kind', 10);
            $table->dateTime('remembered_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_ofx_ids');
        Schema::dropIfExists('accounts');
    }
};
