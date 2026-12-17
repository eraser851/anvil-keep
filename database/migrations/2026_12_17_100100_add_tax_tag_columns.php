<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Keep 0.6's new columns on existing tables (KEEP_0.6_PLAN.md, section I
 * item 2; decision Z4):
 *
 * - categories.suggested_tax_tag_id: the one tag a category can suggest. New
 *   transactions in the category are tagged when they are saved or imported,
 *   marked "by category"; past ones only through a preview.
 * - rules.tax_tag_id: a rule's fourth action, "add a tag", marked "by rule".
 *
 * Both are empty for every existing row, so nothing changes until the person
 * chooses a tag. A tag that is used can't be deleted, only retired; deleting
 * one never used empties these. Nothing is removed, so no data can be lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->foreignId('suggested_tax_tag_id')->nullable()->constrained('tax_tags')->nullOnDelete();
        });

        Schema::table('rules', function (Blueprint $table) {
            $table->foreignId('tax_tag_id')->nullable()->constrained('tax_tags')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tax_tag_id');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('suggested_tax_tag_id');
        });
    }
};
