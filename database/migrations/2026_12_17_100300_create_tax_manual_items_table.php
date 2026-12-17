<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Items typed by hand for a tax year (Keep 0.6, KEEP_0.6_PLAN.md, sections D
 * and I item 7; decision Z13): gifts not in money ("two bags of clothing",
 * at the value the person states) and other hand-typed items, each under a
 * tag, so it counts where that tag's purpose says. Keep values nothing; the
 * amount is the person's own. Made in step 5 with the tags' tables; the
 * charitable screens come in step 8.
 *
 * The link to a document in the vault is added with the vault (step 7). The
 * package's record (tax_packages) comes with the package (step 9). Money is
 * whole cents; nothing is engine-specific.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_manual_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('tax_year');
            // Restrict: a tag that is used can't be deleted, only retired.
            $table->foreignId('tax_tag_id')->constrained('tax_tags')->restrictOnDelete();
            $table->date('date');
            // Who received the gift, or the payee.
            $table->string('recipient', 255);
            $table->text('description')->nullable();
            // A plus amount: the value the person states.
            $table->bigInteger('amount_minor');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['tax_year', 'tax_tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_manual_items');
    }
};
