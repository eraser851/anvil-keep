<?php

namespace App\Taxes;

/**
 * What a tax tag is for (Keep 0.6, plan section A). It only decides where the
 * tag's total appears on the Year tab and in the package; it says nothing
 * about what applies to anyone.
 */
enum TagPurpose: string
{
    case Medical = 'medical';
    case Charitable = 'charitable';
    case Withholding = 'withholding';
    case EstimatedPayment = 'estimated_payment';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Medical => 'Medical',
            self::Charitable => 'Charitable giving',
            self::Withholding => 'Withholding',
            self::EstimatedPayment => 'Estimated payment',
            self::Other => 'Other',
        };
    }
}
