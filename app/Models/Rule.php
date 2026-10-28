<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A rule that learned something (Keep 0.2, plan decision V6): when a
 * transaction's bank text or tidy payee matches, set its payee, its category,
 * or mark it as a transfer to one of your accounts. See App\Rules\RuleService.
 *
 * @property int $id
 * @property int $position
 * @property string $name
 * @property bool $enabled
 * @property string $match_field bank or payee
 * @property string $match_op contains, starts_with or is
 * @property string $match_text
 * @property int|null $account_id
 * @property string|null $direction in or out
 * @property int|null $amount_min_minor
 * @property int|null $amount_max_minor
 * @property string|null $set_payee
 * @property int|null $set_category_id
 * @property int|null $set_transfer_account_id
 * @property-read Account|null $account
 * @property-read Category|null $category
 * @property-read Account|null $transferAccount
 */
#[Unguarded]
class Rule extends Model
{
    public const BANK = 'bank';

    public const PAYEE = 'payee';

    public const CONTAINS = 'contains';

    public const STARTS_WITH = 'starts_with';

    public const IS = 'is';

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'enabled' => 'boolean',
            'account_id' => 'integer',
            'amount_min_minor' => 'integer',
            'amount_max_minor' => 'integer',
            'set_category_id' => 'integer',
            'set_transfer_account_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'set_category_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function transferAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'set_transfer_account_id');
    }

    public function setsPayee(): bool
    {
        return $this->set_payee !== null && $this->set_payee !== '';
    }

    public function setsCategory(): bool
    {
        return $this->set_category_id !== null;
    }

    public function setsTransfer(): bool
    {
        return $this->set_transfer_account_id !== null;
    }

    /**
     * What the rule is, for the activity history.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'position' => $this->position,
            'name' => $this->name,
            'enabled' => $this->enabled,
            'match_field' => $this->match_field,
            'match_op' => $this->match_op,
            'match_text' => $this->match_text,
            'account_id' => $this->account_id,
            'direction' => $this->direction,
            'amount_min_minor' => $this->amount_min_minor,
            'amount_max_minor' => $this->amount_max_minor,
            'set_payee' => $this->set_payee,
            'set_category_id' => $this->set_category_id,
            'set_transfer_account_id' => $this->set_transfer_account_id,
        ];
    }
}
