<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What happens in an investment account (Keep 0.5, plan sections C, D, G and
 * K, decisions Y6 to Y9, Y12, Y16 and Y18).
 *
 * - investment_activities: one row per activity, in an account, on a date, of
 *   a kind (App\Invest\ActivityKind): buy, sell, dividend, reinvested_dividend,
 *   interest, fee, split, cash_in_lieu, symbol_change, transfer_out,
 *   transfer_in, received, trade or opening. Each kind uses the columns it
 *   needs and leaves the rest empty. Money is whole cents and always a plus
 *   amount here (its direction comes from the kind): amount_minor is a buy's
 *   cost, a sale's proceeds, a dividend, interest, a stand-alone fee, cash in
 *   lieu, or the dollar value of a trade or of received coins; fee_minor is
 *   a buy's or a sale's fee, or the dollar value of a transfer's network fee
 *   (empty when the file gave none: such a transfer is refused).
 *   transaction_id is the activity's own cash row (for a reinvested dividend,
 *   the dividend's money in); a trade leg's cash row names the activity back
 *   in transactions.investment_activity_id (see the next migration).
 * - lot_picks: the lots a sale by chosen lots takes, and how much of each, by
 *   the activity that made each lot, so a replay keeps the choice.
 * - holding_methods: first in, first out (the default, with no row), chosen
 *   lots, or average cost, per security per account; fixed after the first
 *   sale (Keep's own rule, not a tax rule).
 * - investment_mappings: how an account's activity file is read: its columns,
 *   its actions mapped to kinds, its sign rule and date format.
 *
 * Quantities and prices are plain decimal text, never added up or compared in
 * SQL (see the securities migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('investment_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            // Empty for interest and for a fee that names no security.
            $table->foreignId('security_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->date('date');
            // An opening position's acquired date; empty for every other kind (they are acquired on their date).
            $table->date('acquired_on')->nullable();
            // Plain decimal text at the security's scale. Always a plus quantity.
            $table->string('quantity', 50)->nullable();
            // Plain decimal text, up to 12 places: the price a file or a person gave, kept as given.
            $table->string('price', 40)->nullable();
            $table->bigInteger('amount_minor')->nullable();
            $table->bigInteger('fee_minor')->nullable();
            // An opening position's basis; empty with basis_unknown for "unknown".
            $table->bigInteger('basis_minor')->nullable();
            $table->boolean('basis_unknown')->default(false);
            // A split: new shares for old (4 and 1; 1 and 10 for a reverse split).
            $table->unsignedInteger('ratio_new')->nullable();
            $table->unsignedInteger('ratio_old')->nullable();
            // A transfer's other account.
            $table->foreignId('other_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            // The other half of a transfer; each half names the other.
            $table->foreignId('peer_activity_id')->nullable()->unique()->constrained('investment_activities')->nullOnDelete();
            // A trade: the coin got and how much of it (security_id and quantity are the coin given).
            $table->foreignId('other_security_id')->nullable()->constrained('securities')->restrictOnDelete();
            $table->string('other_quantity', 50)->nullable();
            // A transfer's network fee paid in the coin, plain decimal text at the coin's scale.
            $table->string('fee_quantity', 50)->nullable();
            // A symbol change: the symbol and name before and after.
            $table->string('old_symbol', 20)->nullable();
            $table->string('new_symbol', 20)->nullable();
            $table->string('old_name', 100)->nullable();
            $table->string('new_name', 100)->nullable();
            // The activity's own cash row in the account.
            $table->foreignId('transaction_id')->nullable()->constrained()->restrictOnDelete();
            // The file it came from, its line, and the file's own id for the row.
            $table->foreignId('import_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('import_line')->nullable();
            $table->string('external_id', 100)->nullable();
            $table->string('memo', 255)->nullable();
            $table->timestamps();

            $table->index(['account_id', 'date']);
            $table->index(['security_id', 'date']);
            $table->index('import_id');
        });

        Schema::create('lot_picks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_activity_id')->constrained('investment_activities')->cascadeOnDelete();
            // The activity that made the lot (its buy, opening position, reinvestment, received coins or trade).
            $table->foreignId('origin_activity_id')->constrained('investment_activities')->cascadeOnDelete();
            // Plain decimal text at the security's scale.
            $table->string('quantity', 50);
            $table->timestamps();
        });

        Schema::create('holding_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('security_id')->constrained()->cascadeOnDelete();
            // fifo, chosen or average (App\Invest\LotMethod).
            $table->string('method', 10);
            // When the first sale fixed it; empty while it can still change.
            $table->timestamp('fixed_at')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'security_id']);
        });

        Schema::create('investment_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained()->cascadeOnDelete();
            // SHA-256 of the file's column names, to tell when a file's columns change.
            $table->char('columns_key', 64);
            // Which column holds what, as JSON.
            $table->text('columns');
            // The file's actions mapped to kinds ("Reinvestment" to reinvested_dividend), as JSON.
            $table->text('actions');
            // How a quantity's sign is read: by the action, or minus for money out.
            $table->string('sign_rule', 20);
            $table->string('date_format', 20);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('investment_mappings');
        Schema::dropIfExists('holding_methods');
        Schema::dropIfExists('lot_picks');
        Schema::dropIfExists('investment_activities');
    }
};
