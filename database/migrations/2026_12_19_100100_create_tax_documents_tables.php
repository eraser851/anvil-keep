<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Taxes › Documents (Keep 0.6, KEEP_0.6_PLAN.md, sections B and I item 5;
 * decisions Z7 and Z8), and the document links that steps 5 and 8 left for
 * the vault (section I items 6 and 7).
 *
 * - tax_documents: a paper for a tax year: its title, its kind (Wage
 *   statement, Brokerage statement, Interest or dividends, Receipt, Letter,
 *   Other), who sent it, the date received, a note, the name and type it came
 *   with, and its encrypted file (stored_files). An "expected" row is one
 *   copied from last year's list (Z8): no file until one arrives. A removed
 *   document waits 30 days under "Removed" (removed_at) before its file and
 *   row go.
 * - tax_document_links: what a document supports: a transaction, a split line
 *   or a tag. Each goes when what it points at goes.
 * - tax_payments.tax_document_id and tax_manual_items.tax_document_id: the
 *   document a payment (or a figure typed from a statement) or a gift not in
 *   money was taken from. Emptied if the document goes.
 *
 * Schema builder only, the same on SQLite, MySQL and MariaDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('tax_year');
            $table->string('title', 255);
            $table->string('kind', 50);
            $table->string('from_name', 255)->nullable();
            $table->date('received_on')->nullable();
            $table->text('note')->nullable();
            // Empty while an expected row waits for its file.
            $table->foreignId('stored_file_id')->nullable()->constrained('stored_files')->restrictOnDelete();
            $table->string('original_name', 255)->nullable();
            $table->string('media_type', 50)->nullable();
            $table->boolean('expected')->default(false);
            $table->unsignedBigInteger('added_by')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->index(['tax_year', 'removed_at']);
        });

        Schema::create('tax_document_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_document_id')->constrained('tax_documents')->cascadeOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_split_id')->nullable()->constrained('transaction_splits')->cascadeOnDelete();
            $table->foreignId('tax_tag_id')->nullable()->constrained('tax_tags')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['tax_document_id', 'transaction_id', 'transaction_split_id', 'tax_tag_id'], 'tax_document_links_unique');
            $table->index('transaction_id');
            $table->index('tax_tag_id');
        });

        Schema::table('tax_payments', function (Blueprint $table) {
            $table->foreignId('tax_document_id')->nullable()->constrained('tax_documents')->nullOnDelete();
        });

        Schema::table('tax_manual_items', function (Blueprint $table) {
            $table->foreignId('tax_document_id')->nullable()->constrained('tax_documents')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tax_manual_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tax_document_id');
        });

        Schema::table('tax_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tax_document_id');
        });

        Schema::dropIfExists('tax_document_links');
        Schema::dropIfExists('tax_documents');
    }
};
