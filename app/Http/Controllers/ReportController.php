<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use App\Reports\Chart;
use App\Reports\ReportCsv;
use App\Reports\ReportRange;
use App\Reports\Reports;
use App\Support\DateOnly;
use App\Support\Month;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Spending › Reports (Keep 0.3, plan decisions W8 and W9; mockup questions
 * WM8 to WM12): spending by category over time, money in and out by month,
 * and net worth over time. Each has a date range (a plain GET form), the
 * table behind its chart, its table as a CSV file (?format=csv) and print
 * rules; printing is the browser's own Print, so there is no button.
 */
class ReportController extends Controller
{
    public function __construct(private readonly Reports $reports) {}

    public function spending(Request $request): View|Response
    {
        $range = $this->range($request);
        $report = $this->reports->spending($range->from, $range->to);

        if ($this->wantsFile($request)) {
            return $this->file(ReportCsv::spending($report), 'keep-spending-by-category', $range);
        }

        return view('reports.spending', $this->common($range) + [
            'report' => $report,
            'multiples' => Chart::multiples($report, $this->today()),
        ]);
    }

    public function inOut(Request $request): View|Response
    {
        $range = $this->range($request);
        $report = $this->reports->inOut($range->from, $range->to);

        if ($this->wantsFile($request)) {
            return $this->file(ReportCsv::inOut($report), 'keep-money-in-and-out', $range);
        }

        return view('reports.in-out', $this->common($range) + [
            'report' => $report,
            'chart' => Chart::inOut($report->rows, $report->partial, $this->today()),
        ]);
    }

    public function netWorth(Request $request): View|Response
    {
        $range = $this->range($request);
        $report = $this->reports->netWorth($range->from, $range->to);

        if ($this->wantsFile($request)) {
            return $this->file(ReportCsv::netWorth($report), 'keep-net-worth', $range);
        }

        return view('reports.net-worth', $this->common($range) + [
            'report' => $report,
            'chart' => Chart::netWorth($report),
        ]);
    }

    private function range(Request $request): ReportRange
    {
        return ReportRange::from($request->query('from'), $request->query('to'), Month::current());
    }

    private function today(): string
    {
        return Clock::date();
    }

    /** @return array<string, mixed> */
    private function common(ReportRange $range): array
    {
        return ['range' => $range, 'today' => DateOnly::today()];
    }

    private function wantsFile(Request $request): bool
    {
        return $request->query('format') === 'csv';
    }

    private function file(string $contents, string $name, ReportRange $range): Response
    {
        return response($contents, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'-'.$range->from.'-to-'.$range->to.'.csv"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}
