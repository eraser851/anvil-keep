<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Sample data (Keep 0.2, plan decision V11): every row the sample household
 * added, by table and id, so removing it deletes exactly what it added and
 * nothing else. While any row is listed here, every page says "Sample data".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sample_rows', function (Blueprint $table) {
            $table->id();
            $table->string('table_name', 64);
            $table->unsignedBigInteger('row_id');

            $table->index(['table_name', 'row_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sample_rows');
    }
};
