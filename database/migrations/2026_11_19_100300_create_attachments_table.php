<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Files attached to a transaction, such as a receipt (Keep 0.4, plan
 * decision X15). The file itself is in the data folder's attachments store,
 * named by the SHA-256 of its bytes (the shared platform's
 * Anvil\Platform\Files\FileStore), so a file attached twice is stored once;
 * this row keeps the name it was given, its type and size, its hash and who
 * added it. Deleting a transaction deletes its rows; the attachment service
 * removes a stored file no other row uses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            $table->string('original_name', 255);
            // application/pdf, image/jpeg, image/png or image/webp, read from the bytes.
            $table->string('media_type', 50);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            // The person who added it.
            $table->unsignedBigInteger('added_by')->nullable();
            $table->timestamps();

            $table->index('sha256');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
