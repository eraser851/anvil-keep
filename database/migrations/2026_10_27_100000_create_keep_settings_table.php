<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The household's own choices that belong with its finances, so they travel
 * in every export and backup (Keep 0.2): how the household budgets (amounts
 * per category, or envelopes; plan decision V3) and whether imported payees
 * are tidied (V5). One row per setting; a setting with no row has its default
 * (App\Settings\HouseholdSettings).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keep_settings', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('keep_settings');
    }
};
