<?php

namespace App\Categories;

/**
 * Whether a category counts as money in (income) or money out (spending).
 */
enum CategoryKind: string
{
    case In = 'in';
    case Out = 'out';

    public function label(): string
    {
        return $this === self::In ? 'Money in' : 'Money out';
    }
}
