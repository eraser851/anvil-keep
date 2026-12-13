<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Lots and sale pieces (Keep 0.5, plan sections D and E, decision Y15).
 *
 * Both are DERIVED: App\Invest\Lots works them out by replaying the
 * activities in order (App\Invest\Replay) and writes them again, in one
 * database transaction, whenever an activity changes. Nothing else writes
 * them. They are kept, and carried in backups and exports, so a restore needs
 * no rebuild and a page needs no replay.
 *
 * - lots: what an account holds of a security, piece by piece: the activity
 *   that made it (a lot moved between your own accounts keeps its origin, its
 *   acquired date and its basis), the quantity and basis it came into the
 *   account with, and what is still open. A closed lot stays, with nothing
 *   open. For a fund at average cost, basis_open_minor is the lot's share of
 *   the pool. Basis unknown: both basis columns empty, basis_unknown on.
 * - sale_pieces: one per lot a sale touched (a sale, the coin given in a
 *   trade, cash in lieu, or a transfer's network fee): its quantity, its share
 *   of the net proceeds, its basis (empty when the lot's basis is unknown),
 *   the dates and the term (short or long, App\Invest\HoldingPeriod).
 *
 * Quantities are plain decimal text, never added up or compared in SQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('security_id')->constrained()->cascadeOnDelete();
            $table->foreignId('origin_activity_id')->constrained('investment_activities')->cascadeOnDelete();
            $table->date('acquired_on');
            // Plain decimal text at the security's scale.
            $table->string('quantity_original', 50);
            $table->string('quantity_open', 50);
            $table->bigInteger('basis_original_minor')->nullable();
            $table->bigInteger('basis_open_minor')->nullable();
            $table->boolean('basis_unknown')->default(false);
            $table->timestamps();

            $table->index(['account_id', 'security_id']);
        });

        Schema::create('sale_pieces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_activity_id')->constrained('investment_activities')->cascadeOnDelete();
            $table->foreignId('origin_activity_id')->constrained('investment_activities')->cascadeOnDelete();
            // Plain decimal text at the security's scale.
            $table->string('quantity', 50);
            $table->bigInteger('proceeds_minor');
            // Empty when the lot's basis is unknown ("basis missing").
            $table->bigInteger('basis_minor')->nullable();
            $table->date('acquired_on');
            $table->date('sold_on');
            // short or long.
            $table->string('term', 5);
            $table->timestamps();

            $table->index('sold_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_pieces');
        Schema::dropIfExists('lots');
    }
};
