<?php

namespace App\Models;

use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * An estimated payment, or withholding typed from a statement (Keep 0.6, plan
 * section C): what was paid, never what is owed. Its tax year is its own
 * field, not its date's. The screens come in 0.6's step 8.
 *
 * @property int $id
 * @property int $tax_year
 * @property string $paid_to
 * @property string $kind estimated, extension or other
 * @property string|null $period
 * @property CarbonImmutable|null $due_on
 * @property CarbonImmutable $paid_on
 * @property int $amount_minor
 * @property int|null $transaction_id
 * @property int|null $transaction_split_id
 * @property bool $from_statement
 * @property string|null $note
 */
#[Unguarded]
class TaxPayment extends Model
{
    protected function casts(): array
    {
        return [
            'tax_year' => 'integer',
            'due_on' => DateOnly::class,
            'paid_on' => DateOnly::class,
            'amount_minor' => 'integer',
            'transaction_id' => 'integer',
            'transaction_split_id' => 'integer',
            'from_statement' => 'boolean',
        ];
    }
}
