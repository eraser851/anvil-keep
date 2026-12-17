<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A target the person typed for a tax year and a payee (Keep 0.6, plan
 * section C, Z12). Keep never suggests one. The screens come in step 8.
 *
 * @property int $id
 * @property int $tax_year
 * @property string $paid_to
 * @property int $amount_minor
 * @property string|null $note
 */
#[Unguarded]
class TaxTarget extends Model
{
    protected function casts(): array
    {
        return [
            'tax_year' => 'integer',
            'amount_minor' => 'integer',
        ];
    }
}
