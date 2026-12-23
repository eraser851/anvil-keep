<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The household's people beside its owner (Keep 0.7, KEEP_0.7_PLAN.md,
 * sections B and F; decisions H2 to H4): what each may do, whether they may
 * sign in, and a one-time code's state. Their name, sign-in name and password
 * stay in "users". A person is never deleted, only turned off or removed, so
 * the history keeps every name.
 *
 * The owner has no row here: the owner is the first account, as the shared
 * platform says (Anvil\Platform\Support\Owner). An account that is neither the
 * first nor in this table can't use Keep. (No version before 0.7 has a way to
 * make a second account, so an upgrade leaves nobody out.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('household_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            // member or viewer (App\People\Role).
            $table->string('role', 10);
            // False once turned off or removed: signed out everywhere, and no signing in.
            $table->boolean('active')->default(true);
            // While a one-time code waits to be used: when it runs out (UTC). Null otherwise.
            $table->dateTime('code_expires_at')->nullable();
            // The password is a one-time code: nothing opens until they choose their own.
            $table->boolean('must_choose_password')->default(false);
            // Who added them, kept as it was (not a foreign key), as the history keeps its user.
            $table->unsignedBigInteger('added_by')->nullable();
            $table->dateTime('removed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_people');
    }
};
