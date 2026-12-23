<?php

namespace App\Models;

use Anvil\Platform\Backup\BackupFormat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One encrypted file in the data folder's "vault" store, shared by attachments
 * and tax documents (Keep 0.6, plan sections B and I item 4; App\Vault\Vault).
 * The file on disk is named by encrypted_sha256; plain_sha256 is checked after
 * every decrypt.
 *
 * @property int $id
 * @property int $vault_key_id
 * @property string $encrypted_sha256
 * @property string $plain_sha256
 * @property int $plain_bytes
 * @property int $encrypted_bytes
 * @property string $wrapped_file_key
 * @property string $stream_header base64
 * @property string $cipher
 * @property int $chunk_bytes
 * @property CarbonImmutable $encrypted_at
 * @property CarbonImmutable|null $sealed_while_locked added while the vault was locked and not yet settled (Keep 0.7): its key is sealed to the vault's public half
 */
#[Unguarded]
class StoredFile extends Model
{
    protected $hidden = ['wrapped_file_key', 'stream_header'];

    protected function casts(): array
    {
        return [
            'vault_key_id' => 'integer',
            'plain_bytes' => 'integer',
            'encrypted_bytes' => 'integer',
            'chunk_bytes' => 'integer',
            'encrypted_at' => 'immutable_datetime',
            'sealed_while_locked' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<VaultKey, $this> */
    public function vaultKey(): BelongsTo
    {
        return $this->belongsTo(VaultKey::class);
    }

    /** "1.0 KB", the plain file's size. */
    public function size(): string
    {
        return BackupFormat::size($this->plain_bytes);
    }
}
