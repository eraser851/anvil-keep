<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use App\Http\Controllers\Concerns\ChoosesWhose;
use App\People\Whose;
use App\Reports\Chart;
use App\Reports\ReportCsv;
use App\Reports\ReportRange;
use App\Reports\Reports;
use App\Support\DateOnly;
use App\Support\Month;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Spending › Reports (Keep 0.3, plan decisions W8 and W9; mockup questions
 * WM8 to WM12): spending by category over time, money in and out by month,
 * and net worth over time. Each has a date range (a plain GET form), the
 * table behind its chart, its table as a CSV file (?format=csv) and print
 * rules, and (Keep 0.7) whose accounts are counted; printing is the browser's own Print, so there is no button.
 */
class ReportController extends Controller
{
    use ChoosesWhose;

    public function __construct(private readonly Reports $reports) {}

    public function spending(Request $request): View|Response
    {
        $range = $this->range($request);
        $choice = $this->whose($request);
        $report = $this->reports->spending($range->from, $range->to, $choice['whose']);

        if ($this->wantsFile($request)) {
            return $this->file(ReportCsv::spending($report), 'keep-spending-by-category', $range, $choice['whose']);
        }

        return view('reports.spending', $this->common($range, $choice) + [
            'report' => $report,
            'multiples' => Chart::multiples($report, $this->today()),
        ]);
    }

    public function inOut(Request $request): View|Response
    {
        $range = $this->range($request);
        $choice = $this->whose($request);
        $report = $this->reports->inOut($range->from, $range->to, $choice['whose']);

        if ($this->wantsFile($request)) {
            return $this->file(ReportCsv::inOut($report), 'keep-money-in-and-out', $range, $choice['whose']);
        }

        return view('reports.in-out', $this->common($range, $choice) + [
            'report' => $report,
            'chart' => Chart::inOut($report->rows, $report->partial, $this->today()),
        ]);
    }

    public function netWorth(Request $request): View|Response
    {
        $range = $this->range($request);
        $choice = $this->whose($request);
        $report = $this->reports->netWorth($range->from, $range->to, $choice['whose']);

        if ($this->wantsFile($request)) {
            return $this->file(ReportCsv::netWorth($report), 'keep-net-worth', $range, $choice['whose']);
        }

        return view('reports.net-worth', $this->common($range, $choice) + [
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

    /**
     * @param  array{whose: Whose, whoseChoices: list<Whose>, whoseQuery: array<string, string>}  $choice
     * @return array<string, mixed> query: what a link to a report carries along
     */
    private function common(ReportRange $range, array $choice): array
    {
        return $choice + ['range' => $range, 'today' => DateOnly::today(), 'query' => $range->query() + $choice['whoseQuery']];
    }

    private function wantsFile(Request $request): bool
    {
        return $request->query('format') === 'csv';
    }

    private function file(string $contents, string $name, ReportRange $range, Whose $whose): Response
    {
        $name .= $whose->isEveryone() ? '' : '-'.(Str::slug($whose->label) ?: 'person-'.$whose->key);

        return response($contents, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'-'.$range->from.'-to-'.$range->to.'.csv"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}
