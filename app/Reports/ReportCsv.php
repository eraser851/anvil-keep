<?php

namespace App\Reports;

use App\Export\CsvWriter;
use App\Export\Plain;
use App\Money\Money;

/**
 * Each report's table as a CSV file (Keep 0.3, W8), written by the export's
 * writer (App\Export\CsvWriter), so it is formula-safe and opens right in any
 * spreadsheet: names as text, amounts as plain decimals with a minus for a
 * minus amount, months as 2026-10 and days as 2026-10-24.
 */
final class ReportCsv
{
    public static function spending(SpendingReport $report): string
    {
        $file = new CsvWriter(['Group', 'Category', ...$report->months, 'Total']);

        foreach ($report->groups as $group) {
            foreach ($group['rows'] as $row) {
                $file->row([$group['name'], $row['category']->name, ...self::amounts($row['cells']), self::amount($row['total'])]);
            }
        }

        if (! $report->needsTotal->isZero()) {
            $file->row(['Needs a category', '', ...self::amounts($report->needs), self::amount($report->needsTotal)]);
        }

        $file->row(['Total', '', ...self::amounts($report->totals), self::amount($report->total)]);

        return $file->contents();
    }

    public static function inOut(InOutReport $report): string
    {
        $file = new CsvWriter(['Month', 'Money in', 'Money out', 'Difference']);

        foreach ($report->rows as $month => $row) {
            $file->row([new Plain($month), self::amount($row['in']), self::amount($row['out']), self::amount($row['net'])]);
        }

        $file->row(['Total', self::amount($report->in), self::amount($report->out), self::amount($report->net)]);

        return $file->contents();
    }

    public static function netWorth(NetWorthReport $report): string
    {
        $file = new CsvWriter(['Month end', ...$report->groups(), 'Net worth', 'Change']);

        foreach ($report->rows as $row) {
            $file->row([new Plain($row['day']), ...self::amounts($row['groups']), self::amount($row['net']), self::amount($row['change'])]);
        }

        return $file->contents();
    }

    private static function amount(Money $amount): Plain
    {
        return new Plain($amount->toPlainString());
    }

    /**
     * @param  array<array-key, Money>  $amounts
     * @return list<Plain>
     */
    private static function amounts(array $amounts): array
    {
        return array_values(array_map(self::amount(...), $amounts));
    }
}
