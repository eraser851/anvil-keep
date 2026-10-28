<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A row the sample household added (Keep 0.2, plan decision V11), so
 * removing it deletes exactly that.
 *
 * @property int $id
 * @property string $table_name
 * @property int $row_id
 */
#[Unguarded]
#[Table(name: 'sample_rows', timestamps: false)]
class SampleRow extends Model
{
    protected function casts(): array
    {
        return ['row_id' => 'integer'];
    }
}
