<?php

namespace App\Models;

use App\Vault\VaultCrypto;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * The vault key, kept only sealed: under a key derived from this install's
 * application key (Keep 0.6, plan section B, Z7; App\Vault\VaultKeys), or,
 * with the documents passphrase on (Keep 0.7; App\Vault\Passphrase), under
 * the passphrase and, beside it, under the recovery key. The key itself is
 * never in a row, a log or an export.
 *
 * @property int $id
 * @property string $wrapped_key base64 of the nonce and the sealed key
 * @property string $wrapping how it is sealed (App\Vault\VaultCrypto::WRAPPING)
 * @property string $parameters JSON
 * @property CarbonImmutable|null $rewrapped_at
 * @property string|null $recovery_wrapped_key the same key sealed under the recovery key; this and the rest only with the passphrase on
 * @property string|null $salt base64
 * @property string|null $kdf JSON: the passphrase's derivation and its cost
 * @property string|null $public_key base64
 * @property CarbonImmutable|null $passphrase_on_at
 * @property CarbonImmutable|null $recovery_made_at
 * @property CarbonImmutable|null $old_wraps_erased_at
 */
#[Unguarded]
class VaultKey extends Model
{
    protected $hidden = ['wrapped_key', 'recovery_wrapped_key'];

    /** Whether it opens with the documents passphrase, and not with the install's own key. */
    public function hasPassphrase(): bool
    {
        return $this->wrapping === VaultCrypto::PASSPHRASE_WRAPPING;
    }

    protected function casts(): array
    {
        return [
            'rewrapped_at' => 'immutable_datetime',
            'passphrase_on_at' => 'immutable_datetime',
            'recovery_made_at' => 'immutable_datetime',
            'old_wraps_erased_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
