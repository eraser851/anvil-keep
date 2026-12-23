<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A file added while the vault is locked (Keep 0.7, KEEP_0.7_PLAN.md, sections
 * C and F item 4; decision H13): when it was. Its wrapped_file_key is then
 * sealed to the vault's public half; the next unlock wraps it again as 0.6
 * does and empties this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stored_files', function (Blueprint $table) {
            $table->timestamp('sealed_while_locked')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stored_files', function (Blueprint $table) {
            $table->dropColumn('sealed_while_locked');
        });
    }
};
