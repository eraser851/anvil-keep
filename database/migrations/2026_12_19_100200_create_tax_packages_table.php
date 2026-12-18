<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The year-end packages made (Keep 0.6, KEEP_0.6_PLAN.md, sections F and I
 * item 7; decisions Z14 and Z16). The ZIP is made when the person asks and
 * not kept (Z16): this row records that one was made, for which year, when,
 * by whom, with which sections and whether the documents were in it, and the
 * SHA-256 of its manifest. "contents" is what each row of its CSVs said (a
 * fingerprint and a short description per row, in JSON), so the Year and
 * Package tabs can say "Changed since the package of December 2" and list
 * what changed. No file is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_packages', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('tax_year');
            $table->timestamp('made_at');
            $table->unsignedBigInteger('made_by')->nullable();
            $table->char('manifest_sha256', 64);
            $table->string('sections', 255);
            $table->boolean('with_documents')->default(false);
            $table->longText('contents');
            $table->timestamps();

            $table->index(['tax_year', 'made_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_packages');
    }
};
