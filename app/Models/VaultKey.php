<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * The vault key, kept only sealed under a key derived from this install's
 * application key (Keep 0.6, plan section B, Z7; App\Vault\VaultKeys). The
 * key itself is never in a row, a log or an export.
 *
 * @property int $id
 * @property string $wrapped_key base64 of the nonce and the sealed key
 * @property string $wrapping how it is sealed (App\Vault\VaultCrypto::WRAPPING)
 * @property string $parameters JSON
 * @property CarbonImmutable|null $rewrapped_at
 */
#[Unguarded]
class VaultKey extends Model
{
    protected $hidden = ['wrapped_key'];

    protected function casts(): array
    {
        return [
            'rewrapped_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
