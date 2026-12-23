<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The documents passphrase (Keep 0.7, KEEP_0.7_PLAN.md, sections C and F item
 * 3; decisions H10 to H14).
 *
 * One row with columns, not a table of wraps: a vault key has either 0.6's one
 * wrap (under the install key) or exactly two (under the passphrase and under
 * the recovery key), and going from one to the other is then one change of one
 * row. There is no moment, and no row left behind, in which a key has both
 * kinds or neither.
 *
 * - wrapping "passphrase-v1": wrapped_key is the vault key sealed under a key
 *   made from the passphrase with Argon2id, with this row's own salt and cost
 *   (kdf, in JSON); recovery_wrapped_key is the same vault key sealed under the
 *   recovery key. With "install-secret-v1" (0.6) every column here is empty.
 * - public_key: the public half of a key pair made from the vault key, in the
 *   clear, so that a file can be added while the vault is locked.
 * - passphrase_on_at: when the passphrase was turned on; a backup from before
 *   it may carry the vault key. recovery_made_at: the date on the printed key.
 * - old_wraps_erased_at: when the bytes of the wraps before these were last
 *   cleaned out of the SQLite file. Always empty on MySQL and MariaDB, where
 *   Keep can't promise it.
 *
 * Base64 text, as the columns of 0.6.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vault_keys', function (Blueprint $table) {
            $table->string('recovery_wrapped_key', 255)->nullable();
            $table->string('salt', 64)->nullable();
            $table->text('kdf')->nullable();
            $table->string('public_key', 64)->nullable();
            $table->timestamp('passphrase_on_at')->nullable();
            $table->timestamp('recovery_made_at')->nullable();
            $table->timestamp('old_wraps_erased_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('vault_keys')->where('wrapping', 'passphrase-v1')->exists()) {
            throw new RuntimeException('The documents passphrase is on. Going back would lose what opens the documents, so nothing was changed. Turn the passphrase off first.');
        }

        Schema::table('vault_keys', function (Blueprint $table) {
            $table->dropColumn(['recovery_wrapped_key', 'salt', 'kdf', 'public_key', 'passphrase_on_at', 'recovery_made_at', 'old_wraps_erased_at']);
        });
    }
};
