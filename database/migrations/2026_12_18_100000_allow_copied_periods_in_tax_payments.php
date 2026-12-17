<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Copied periods (Keep 0.6, KEEP_0.6_PLAN.md section C, "Copying last year's
 * periods"; mockup payments-first): "Copy last year's periods" makes the
 * same period labels for the next tax year, with any due date the person
 * typed moved one year later, and "Copied periods have no amount and no date
 * paid until you record the payment". So a row of tax_payments may have no
 * date paid and no amount yet. Such a row is a period waiting to be
 * recorded: it counts in no total. Step 5 made both columns required; this
 * lets them be empty. Nothing else changes, and no row is rewritten.
 *
 * Also, withholding typed from a year-end statement (from_statement) has no
 * date paid of its own, so its date may be left empty too.
 *
 * Schema builder only, the same on SQLite, MySQL and MariaDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tax_payments', function (Blueprint $table) {
            $table->date('paid_on')->nullable()->change();
            $table->bigInteger('amount_minor')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Back to required. While a copied period or a statement's figure has no amount or date, this fails: remove those first.
        Schema::table('tax_payments', function (Blueprint $table) {
            $table->date('paid_on')->nullable(false)->change();
            $table->bigInteger('amount_minor')->nullable(false)->change();
        });
    }
};
