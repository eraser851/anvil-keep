<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The activity history (plan decision K4): one row for every add, edit,
 * delete, import and undo, with what the thing was before and after, as JSON.
 * Rows are only ever added. The subject is named by its type and id, not by a
 * foreign key, so the history of a deleted transaction stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_history', function (Blueprint $table) {
            $table->id();
            $table->dateTime('happened_at');
            // Who did it, kept as it was (not a foreign key), so the history outlives the user.
            $table->unsignedBigInteger('user_id')->nullable();
            // For example transaction.edited or import.undone (App\History\Action).
            $table->string('action', 40);
            // account, category, category_group, transaction or import.
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedBigInteger('import_id')->nullable();
            // Changes made together, such as one category set on twelve
            // transactions at once, share a batch id.
            $table->char('batch', 36)->nullable();
            $table->longText('old_values')->nullable();
            $table->longText('new_values')->nullable();

            $table->index(['subject_type', 'subject_id']);
            $table->index('account_id');
            $table->index('import_id');
            $table->index('batch');
            $table->index('happened_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_history');
    }
};
