<?php

namespace App\Invest;

use RuntimeException;

/**
 * An activity's change would alter cash on a finished reconciliation, and the
 * person hasn't been asked: thrown inside ActivityPreview::save() so that the
 * change is undone, and caught there.
 */
final class CashIsReconciled extends RuntimeException
{
    /** @param  list<array<string, string>>  $rows  as ActivityPreview says them */
    public function __construct(public readonly array $rows)
    {
        parent::__construct('The cash of this activity is reconciled.');
    }
}
