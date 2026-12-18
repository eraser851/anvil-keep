<?php

namespace App\Taxes;

use Illuminate\Support\Facades\DB;

/**
 * The tax years the Taxes tabs offer (Keep 0.6, plan section J): every year
 * a tagged item counts in, every year a payment, a target or a hand-typed
 * item or a document (Keep 0.6, the vault) is for, and this year, newest
 * first. The Gains tab adds the years with a sale.
 */
final class TaxYears
{
    public function __construct(private readonly TagTotals $totals) {}

    /**
     * @param  list<int|string>  $more  more years to offer (the Gains tab's sale years)
     * @return list<int> newest first
     */
    public function all(int $current, array $more = []): array
    {
        $years = array_fill_keys($this->totals->years($current), true);

        foreach (['tax_payments', 'tax_targets', 'tax_manual_items', 'tax_documents'] as $table) {
            foreach (DB::table($table)->distinct()->pluck('tax_year') as $year) {
                $years[(int) $year] = true;
            }
        }

        foreach ($more as $year) {
            $years[(int) $year] = true;
        }

        $list = array_keys($years);
        rsort($list);

        return $list;
    }

    /**
     * The year asked for, if it reads as one (1900 to 2200), or this year.
     */
    public static function chosen(mixed $value, int $current): int
    {
        $value = is_string($value) ? $value : '';

        return preg_match('/^\d{4}$/', $value) === 1 && (int) $value >= 1900 && (int) $value <= 2200 ? (int) $value : $current;
    }

    /**
     * The years to offer with the chosen one among them.
     *
     * @param  list<int>  $years
     * @return list<int>
     */
    public static function with(array $years, int $year): array
    {
        if (! in_array($year, $years, true)) {
            $years[] = $year;
            rsort($years);
        }

        return $years;
    }
}
