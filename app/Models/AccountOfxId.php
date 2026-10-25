<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The bank ids an OFX or QFX file names an account by, remembered for one of
 * your accounts so the next file from it is matched without asking (mockup
 * question KM11). The bank's account number is kept only as a hash.
 *
 * @property int $id
 * @property int $account_id
 * @property string $account_key
 * @property string|null $institution_id
 * @property string|null $institution_name
 * @property string|null $last_four
 * @property string $statement_kind
 * @property CarbonImmutable $remembered_at
 */
#[Unguarded]
class AccountOfxId extends Model
{
    protected function casts(): array
    {
        return ['remembered_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
