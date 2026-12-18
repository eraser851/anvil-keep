<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The vault's encrypted file store (Keep 0.6, KEEP_0.6_PLAN.md, section B as
 * corrected December 16, and section I items 3 and 4; decision Z7).
 *
 * - vault_keys: the vault key, a random 256-bit key made the first time a
 *   file is stored, kept only wrapped: sealed with XChaCha20-Poly1305 under a
 *   key derived from this install's application key ("wrapping" names how,
 *   "parameters" the derivation and the cipher, in JSON). A restore wraps it
 *   again under the new install's key (rewrapped_at). Base64 text, so the
 *   table is the same on SQLite, MySQL and MariaDB.
 * - stored_files: one encrypted file in the data folder's "vault" store,
 *   shared by 0.4's attachments and 0.6's tax documents. On disk the file is
 *   named by the SHA-256 of its encrypted bytes (encrypted_sha256), so the
 *   shared export, backup and restore checks work unchanged and the name says
 *   nothing about the plain file. This row keeps the plain file's SHA-256
 *   (checked after every decrypt; one stored file per plain SHA-256), both
 *   sizes, the file's own random key wrapped under the vault key, and the
 *   secretstream header. Nothing plain is on disk.
 * - attachments.stored_file_id: the encrypted copy of an attachment's file.
 *   Empty until the upgrade (App\Vault\AttachmentUpgrade) has encrypted it;
 *   while it is empty, the file is still the plain one in the "attachments"
 *   store, named by attachments.sha256 as in 0.4.
 *
 * Restrict on delete: a stored file goes only when no row uses it, and the
 * vault key only when no stored file does (App\Vault\Vault deletes them).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vault_keys', function (Blueprint $table) {
            $table->id();
            // Base64 of the 24-byte nonce, then the sealed 32-byte key and its 16-byte tag.
            $table->string('wrapped_key', 255);
            $table->string('wrapping', 40);
            $table->text('parameters');
            $table->timestamp('rewrapped_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stored_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vault_key_id')->constrained('vault_keys')->restrictOnDelete();
            $table->char('encrypted_sha256', 64)->unique();
            $table->char('plain_sha256', 64)->unique();
            $table->unsignedBigInteger('plain_bytes');
            $table->unsignedBigInteger('encrypted_bytes');
            // Base64 of the 24-byte nonce, then the sealed 32-byte file key and its 16-byte tag.
            $table->string('wrapped_file_key', 255);
            // Base64 of the 24-byte secretstream header.
            $table->string('stream_header', 64);
            $table->string('cipher', 60);
            $table->unsignedInteger('chunk_bytes');
            $table->timestamp('encrypted_at');
            $table->timestamps();
        });

        Schema::table('attachments', function (Blueprint $table) {
            $table->foreignId('stored_file_id')->nullable()->constrained('stored_files')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stored_file_id');
        });

        Schema::dropIfExists('stored_files');
        Schema::dropIfExists('vault_keys');
    }
};
