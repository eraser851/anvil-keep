<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Tax tags (Keep 0.6, KEEP_0.6_PLAN.md, section A and section I item 1;
 * decisions Z2 to Z6).
 *
 * - tax_tags: the list the person keeps (Taxes › Tags): a name, a purpose
 *   that only decides where its total appears (medical, charitable,
 *   withholding, estimated_payment or other: App\Taxes\TagPurpose), an
 *   optional note, its place in the list, and when it was retired. A tag that
 *   has been used is retired, never deleted, as a category is.
 * - tax_tag_links: a tag on a transaction that isn't split, or on a split
 *   line; never both, never on a split transaction as a whole, never on a
 *   transfer or a trade leg (App\Taxes\TagService keeps these rules, as all of
 *   Keep's rules are kept in the code and tested). Each tag once per item.
 *   Who set it: you, a rule (rule_id) or a category's suggested tag
 *   (category_id). tax_year and moved_reason are the person's "count it in
 *   2026" (decision Z5): empty means the calendar year of the item's date.
 * - tax_tag_dismissals: a tag the person removed from an item, so no rule and
 *   no category ever adds it to that item again ("your own choices win").
 *
 * A tag counts the item's whole amount; its total is worked out in the code
 * (App\Taxes\TagTotals), never stored. Nothing here is engine-specific.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_tags', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('purpose', 20);
            $table->text('note')->nullable();
            // The order the list shows them in, everywhere, from 1.
            $table->unsignedInteger('position');
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->index('position');
        });

        Schema::create('tax_tag_links', function (Blueprint $table) {
            $table->id();
            // Restrict: a tag that is on an item can't be deleted, only retired.
            $table->foreignId('tax_tag_id')->constrained('tax_tags')->restrictOnDelete();
            // One or the other, never both (App\Taxes\TagService). Deleting the item removes its tags;
            // the history keeps both.
            $table->foreignId('transaction_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_split_id')->nullable()->constrained('transaction_splits')->cascadeOnDelete();
            // you, rule or category.
            $table->string('set_by', 10);
            $table->foreignId('rule_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            // The tax year the person moved it to, with the reason they typed (Z5); empty: the year of its date.
            $table->unsignedSmallInteger('tax_year')->nullable();
            $table->text('moved_reason')->nullable();
            $table->timestamps();

            $table->unique(['tax_tag_id', 'transaction_id']);
            $table->unique(['tax_tag_id', 'transaction_split_id']);
            $table->index('transaction_id');
            $table->index('transaction_split_id');
        });

        Schema::create('tax_tag_dismissals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_tag_id')->constrained('tax_tags')->cascadeOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_split_id')->nullable()->constrained('transaction_splits')->cascadeOnDelete();
            // The rule (or category) that had added the tag the person removed, if one had.
            $table->foreignId('rule_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['tax_tag_id', 'transaction_id']);
            $table->unique(['tax_tag_id', 'transaction_split_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_tag_dismissals');
        Schema::dropIfExists('tax_tag_links');
        Schema::dropIfExists('tax_tags');
    }
};
