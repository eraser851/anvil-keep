<?php

namespace App\Models;

use Anvil\Platform\Backup\BackupFormat;
use App\Attachments\AttachmentType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file kept with a transaction, such as a receipt (Keep 0.4, X15). The
 * bytes are in the data folder's attachments store, named by their SHA-256
 * (App\Attachments\AttachmentService); this row keeps the name it was given,
 * its type read from the bytes, its size as stored, its hash and who added it.
 *
 * @property int $id
 * @property int $transaction_id
 * @property string $original_name
 * @property string $media_type application/pdf, image/jpeg, image/png or image/webp
 * @property int $size_bytes
 * @property string $sha256 the plain file's
 * @property int|null $stored_file_id its encrypted file in the vault (Keep 0.6); null until the upgrade has encrypted a file attached before 0.6
 * @property int|null $added_by
 * @property CarbonImmutable|null $created_at
 * @property-read Transaction $transaction
 */
#[Unguarded]
class Attachment extends Model
{
    protected function casts(): array
    {
        return [
            'transaction_id' => 'integer',
            'stored_file_id' => 'integer',
            'size_bytes' => 'integer',
            'added_by' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** Whether it is a picture, shown in the browser; a PDF is always downloaded. */
    public function isImage(): bool
    {
        return AttachmentType::isImage($this->media_type);
    }

    /** "JPEG", "PNG", "WebP" or "PDF". */
    public function typeLabel(): string
    {
        return AttachmentType::label($this->media_type);
    }

    /** "418 KB". */
    public function size(): string
    {
        return BackupFormat::size($this->size_bytes);
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * What it is, for the activity history.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'name' => $this->original_name,
            'media_type' => $this->media_type,
            'size_bytes' => $this->size_bytes,
            'sha256' => $this->sha256,
        ];
    }
}
