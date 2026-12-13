<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Securities and coins, and their prices (Keep 0.5, plan sections B and F,
 * decisions Y4, Y5 and Y11).
 *
 * - securities: what you hold, named by your own symbol. Keep never looks a
 *   symbol up; two accounts holding the same symbol share one security. A
 *   symbol change renames the row and keeps every lot. "scale" is how many
 *   decimal places its quantities have: 6 for shares and funds, 8 for coins
 *   by default, up to 18.
 * - security_prices: a price on a date, by hand or from a file. A price has
 *   up to 12 decimal places.
 *
 * Quantities and prices are TEXT in plain decimal form ("0.12345678"), never
 * floating point and never a decimal column (SQLite has no exact one), and
 * are never added up or compared in SQL: all their arithmetic is brick/math
 * in PHP (App\Money\Quantity and App\Money\Price), and
 * scripts/check-quantities.php fails on SQL arithmetic over them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('securities', function (Blueprint $table) {
            $table->id();
            // Not unique: a symbol a security gave up (a symbol change, a security
            // retired) can be taken by another one later. Keep checks the open ones.
            $table->string('symbol', 20);
            $table->string('name', 100);
            // stock, fund, etf, bond, crypto or other (App\Invest\SecurityType).
            $table->string('type', 10);
            // Decimal places of its quantities, 0 to 18.
            $table->unsignedTinyInteger('scale');
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->index('symbol');
        });

        Schema::create('security_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('security_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            // Plain decimal text, up to 12 places (App\Money\Price).
            $table->string('price', 40);
            // by_hand, price_csv or positions_csv.
            $table->string('source', 15);
            $table->timestamps();

            $table->unique(['security_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_prices');
        Schema::dropIfExists('securities');
    }
};
