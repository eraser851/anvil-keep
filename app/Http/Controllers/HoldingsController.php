<?php

namespace App\Http\Controllers;

use App\Invest\Holdings;
use App\Invest\HoldingValue;
use App\Invest\PriceFiles\PositionsChecks;
use App\Models\Account;
use App\Support\DateOnly;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Plan › Investments › Holdings, the landing page of Plan › Investments (Keep
 * 0.5, plan section I and step 11; mockups YM1 to YM6): what each investment
 * account holds on a day, with its value, basis and unrealized gain, the
 * accounts' and the overall totals, and the warnings: a holding never priced,
 * an old price, a basis missing, and a quantity that differs from the
 * account's last positions file (worked out again against the lots; see
 * {@see PositionsChecks}). Every figure is {@see Holdings}'.
 */
class HoldingsController extends Controller
{
    public function __construct(private readonly Holdings $holdings) {}

    public function index(Request $request): View|RedirectResponse
    {
        [$date, $accountId, $refused] = self::filters($request);

        if ($refused !== null) {
            return $refused;
        }

        $accounts = Holdings::accounts();
        $any = DB::table('investment_activities')->exists();

        if (! $any) {
            return view('investments.holdings.index', ['empty' => true, 'accounts' => $accounts]);
        }

        $on = $this->holdings->on($date, $accountId);

        return view('investments.holdings.index', [
            'empty' => false,
            'accounts' => $accounts,
            'on' => $on,
            'date' => $date,
            'account' => $accountId,
            'notices' => self::notices($on),
            'checks' => self::checks($on),
        ]);
    }

    /**
     * The day and the account from the address: the day defaults to today; a
     * day that isn't a real date goes back with its error under the field.
     *
     * @return array{0: string, 1: ?int, 2: ?RedirectResponse}
     */
    public static function filters(Request $request, string $route = 'plan.investments'): array
    {
        $account = $request->query('account');
        $accountId = is_scalar($account) && ctype_digit((string) $account) && Account::query()->whereKey((int) $account)->exists() ? (int) $account : null;
        $date = $request->query('date');

        if ($date === null || $date === '') {
            return [DateOnly::today()->format('Y-m-d'), $accountId, null];
        }

        if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            return ['', $accountId, redirect()->route($route, array_filter(['account' => $accountId]))
                ->withErrors(['date' => 'Enter a real date, such as 2026-10-31.'])->withInput(['date' => is_string($date) ? $date : ''])];
        }

        return [$date, $accountId, null];
    }

    /**
     * The warnings above the table, in the mockups' words: never priced, an
     * old price, a basis missing.
     *
     * @param  array<string, mixed>  $on
     * @return list<array{kind: string, security_id: int, symbol: string, name: string, account: Account, value: HoldingValue}>
     */
    public static function notices(array $on): array
    {
        $notices = [];

        foreach ($on['accounts'] as $row) {
            foreach ($row['holdings'] as $h) {
                $v = $h['value'];
                $kind = match (true) {
                    $v->label !== null => 'never_priced',
                    $v->basisOpen === null => 'basis_missing',
                    $v->oldPrice => 'old_price',
                    default => null,
                };

                if ($kind !== null) {
                    $notices[] = ['kind' => $kind, 'security_id' => $h['security_id'], 'symbol' => $h['symbol'], 'name' => $h['name'], 'account' => $row['account'], 'value' => $v];
                }
            }
        }

        return $notices;
    }

    /**
     * Each listed account's last positions file, checked again now; only the
     * ones with a difference, or too large for Keep to keep their quantities
     * (decision (yyy): the page says so, calmly).
     *
     * @param  array<string, mixed>  $on
     * @return array<int, array<string, mixed>> by account id
     */
    private static function checks(array $on): array
    {
        $checks = [];

        foreach ($on['accounts'] as $row) {
            $check = app(PositionsChecks::class)->check($row['account']->id);

            if ($check !== null && ($check['differences'] !== [] || $check['too_large'])) {
                $checks[$row['account']->id] = $check + ['account' => $row['account']];
            }
        }

        return $checks;
    }
}
