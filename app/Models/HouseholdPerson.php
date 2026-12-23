<?php

namespace App\Models;

use App\People\Role;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A person of the household beside its owner (Keep 0.7): their role and
 * whether they may sign in. App\People\People makes and changes them.
 *
 * @property int $id
 * @property int $user_id
 * @property Role $role
 * @property bool $active
 * @property CarbonImmutable|null $code_expires_at
 * @property bool $must_choose_password
 * @property int|null $added_by
 * @property CarbonImmutable|null $removed_at
 * @property-read User $user
 */
#[Unguarded]
#[Table(name: 'household_people')]
class HouseholdPerson extends Model
{
    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The first word of their name, as "Sam's one-time code" says it. */
    public function firstName(): string
    {
        return Str::before($this->user->name, ' ');
    }

    public function maySignIn(): bool
    {
        return $this->active && $this->removed_at === null;
    }

    /** A one-time code past its 48 hours. */
    public function codeRanOut(CarbonImmutable $now): bool
    {
        return $this->must_choose_password && ($this->code_expires_at === null || $now->greaterThanOrEqualTo($this->code_expires_at));
    }

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'role' => Role::class,
            'active' => 'boolean',
            'code_expires_at' => 'immutable_datetime',
            'must_choose_password' => 'boolean',
            'added_by' => 'integer',
            'removed_at' => 'immutable_datetime',
        ];
    }
}
