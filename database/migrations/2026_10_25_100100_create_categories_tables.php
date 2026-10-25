<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Categories in one level of groups (plan decision K5). Each category has its
 * own kind, money in or money out, which starts as its group's (mockup
 * question KM18). A used category is retired, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('category_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // "in" or "out": the kind a new category in this group starts with.
            $table->string('kind', 3);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_group_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            // "in" (money in) or "out" (money out).
            $table->string('kind', 3);
            $table->unsignedInteger('position')->default(0);
            // A retired category stays on its transactions and can't be chosen for new ones.
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->index(['category_group_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
        Schema::dropIfExists('category_groups');
    }
};
