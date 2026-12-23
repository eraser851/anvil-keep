<?php

namespace App\Support;

use App\Accounts\AccountKind;
use App\Balances\Balances;
use App\Budget\BudgetMonth;
use App\Invest\Holdings;
use App\Invest\PriceFiles\PositionsChecks;
use App\Models\Account;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Money\Money;
use App\Plan\CashFlow\AccountProjection;
use App\Plan\CashFlow\CashFlow;
use App\Plan\Gauge\Gauge;
use App\Plan\Gauge\GaugeFigures;
use App\Reconcile\ReconciliationService;
use App\Recurring\RecurringService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * Home's "What needs doing" (Keep 0.3, the design critique of November 13;
 * mockup question WM13), in this order:
 *
 * - Keep 0.4 (X8, X4, X18; mockup XM1): the low-balance warning, one line
 *   for each account that cash flow warns about in its default view (its
 *   horizon and everyday spending as the Cash flow tab opens), the earliest
 *   first; then the emergency-fund gauge's one line, once it has a number.
 *   Home gains no chart;
 * - transactions that need a category, with the first few payees;
 * - bills, subscriptions and paychecks not seen yet;
 * - categories over their budget this month;
 * - statements: a reconciliation not finished, one changed since it was
 *   finished, and an account's next statement once its end has passed (the
 *   last statement's date a month on), for accounts that have been
 *   reconciled before. An account never reconciled isn't asked about;
 * - Keep 0.5 (step 12, mockup home): an investment account's last positions
 *   file that differs from Keep's lots (worked out again now), one line per
 *   security, and a holding never priced, one line per security.
 *
 * Each item is a link to where it is done, and a quieter line of detail.
 */
final class WhatNeedsDoing
{
    public function __construct(
        private readonly Balances $balances,
        private readonly RecurringService $recurring,
        private readonly ReconciliationService $reconciliations,
        private readonly CashFlow $cashFlow,
        private readonly Gauge $gauge,
    ) {}

    /**
     * @return list<array{what: string, href: string, detail: string|HtmlString}>
     */
    public function items(CarbonImmutable $today, ?BudgetMonth $budget): array
    {
        $items = [...$this->warnings($today), ...$this->gaugeLine($today)];
        $need = $this->balances->needCategory();

        if ($need > 0) {
            $payees = Transaction::query()->needingCategory()->whereNotNull('payee')
                ->orderBy('payee')->distinct()->limit(4)->pluck('payee')->all();
            $shown = array_slice($payees, 0, 3);
            $items[] = [
                'what' => Show::count($need, 'transaction').' '.($need === 1 ? 'needs' : 'need').' a category',
                'href' => route('spending', ['category' => 'none', 'month' => 'all']),
                'detail' => count($payees) > 3 ? implode(', ', $shown).' and others' : Show::list($shown),
            ];
        }

        foreach ($this->recurring->notSeenYet($today) as $entry) {
            $item = $entry['item'];
            $items[] = [
                'what' => $item->name.' not seen yet',
                'href' => route('bills.index'),
                'detail' => new HtmlString(e('Expected ').'<time datetime="'.e(Show::iso($entry['date'])).'">'.e(Show::monthDay($entry['date'])).'</time>, <span class="amount">'.e($item->amount()->format()).'</span>'),
            ];
        }

        foreach ($budget?->over() ?? [] as $line) {
            $items[] = [
                'what' => $line->category->name.' is over its budget',
                'href' => route('budget.category', [$line->category, 'month' => $budget->month]),
                'detail' => new HtmlString('By <span class="amount">'.e($line->left->abs()->format()).'</span> in '.e(Month::name($budget->month))),
            ];
        }

        foreach ($this->reconciliations->unfinished() as $open) {
            $items[] = [
                'what' => $open->account->name.': the reconciliation of the '.$open->statement_date->format('F').' statement isn\'t finished',
                'href' => route('reconciliations.show', $open),
                'detail' => 'Started '.Show::shortDay($open->started_at->setTimezone(config('app.timezone'))),
            ];
        }

        $changed = Reconciliation::query()->with('account')->where('state', Reconciliation::FINISHED)->whereNotNull('changed_at')
            ->orderBy('statement_date')->orderBy('id')->get();

        foreach ($changed as $statement) {
            $items[] = [
                'what' => $statement->account->name.': the '.$statement->statement_date->format('F').' statement changed since it was reconciled',
                'href' => route('accounts.show', $statement->account),
                'detail' => 'Reconciled to '.Show::shortDay($statement->statement_date),
            ];
        }

        $todayText = $today->format('Y-m-d');

        foreach (Account::query()->active()->orderBy('id')->get() as $account) {
            if ($this->reconciliations->open($account) !== null) {
                continue;
            }

            $last = $this->reconciliations->lastFinished($account);

            if ($last === null) {
                continue;
            }

            $next = $last->statement_date->addMonthsNoOverflow(1);

            if ($next->format('Y-m-d') < $todayText) {
                $items[] = [
                    'what' => $account->name.': the '.$next->format('F').' statement isn\'t reconciled',
                    // A viewer looks at the account; only someone who can change it starts a reconciliation (Keep 0.7).
                    'href' => Gate::allows('change-household') ? route('reconcile.create', ['account' => $account->id]) : route('accounts.show', $account),
                    'detail' => 'Last reconciled to '.Show::monthDay($last->statement_date),
                ];
            }
        }

        return [...$items, ...$this->investmentLines($today)];
    }

    /**
     * Keep 0.5's two lines (step 12, mockup home): "MWIDX: Keep has
     * 165.198708, the positions file 165.512300" (Harborview Brokerage,
     * checked Oct 31), and "Lantern Mills Group has no price" (valued at
     * cost, $410.00). Nothing is worked out without investment activity.
     *
     * @return list<array{what: string, href: string, detail: string|HtmlString}>
     */
    private function investmentLines(CarbonImmutable $today): array
    {
        if (! DB::table('investment_activities')->exists()) {
            return [];
        }

        $items = [];

        foreach (Holdings::accounts() as $account) {
            if ($account->archived_at !== null) {
                continue;
            }

            $check = app(PositionsChecks::class)->check($account->id);

            foreach ($check['differences'] ?? [] as $d) {
                $items[] = [
                    'what' => $d['symbol'].': Keep has '.($d['keep']?->toPlainString() ?? '0').', the positions file '.($d['file'] ?? 'none'),
                    'href' => route('plan.investments', ['date' => $check['date'], 'account' => $account->id]),
                    'detail' => $account->name.', checked '.Show::monthDay($check['date']),
                ];
            }
        }

        $never = [];

        foreach (app(Holdings::class)->on($today->format('Y-m-d'))['accounts'] as $row) {
            if ($row['account']->archived_at !== null) {
                continue;
            }

            foreach ($row['holdings'] as $h) {
                if ($h['value']->price === null) {
                    $id = $h['security_id'];
                    $never[$id] = ['name' => $h['name'], 'value' => ($never[$id]['value'] ?? Money::zero())->plus($h['value']->value), 'missing' => ($never[$id]['missing'] ?? false) || $h['value']->basisOpen === null];
                }
            }
        }

        foreach ($never as $id => $n) {
            $items[] = [
                'what' => $n['name'].' has no price',
                'href' => route('plan.investments.prices', ['security' => $id]),
                'detail' => new HtmlString(e($n['missing'] ? 'Valued at the basis that is known, ' : 'Valued at cost, ').'<span class="amount">'.e($n['value']->format()).'</span>'),
            ];
        }

        return $items;
    }

    /**
     * The low-balance warning (X8): "Wallet cash may go below your cushion on
     * Nov 22", with the projected balance, the cushion and the cause.
     *
     * @return list<array{what: string, href: string, detail: string|HtmlString}>
     */
    private function warnings(CarbonImmutable $today): array
    {
        if ($this->cashFlow->accounts()->isEmpty()) {
            return [];
        }

        $projection = $this->cashFlow->project($today->format('Y-m-d'), $this->cashFlow->defaultHorizon(), $this->cashFlow->defaultEveryday());

        return array_map(static function (AccountProjection $p): array {
            $w = $p->warning;
            $zero = $p->cushion->isZero();
            $detail = 'Projected <span class="amount">'.e($w['balance']->format()).'</span>, '
                .($zero ? 'below zero' : 'below <span class="amount">'.e($p->cushion->format()).'</span>')
                .', from '.($w['cause'] === null ? 'everyday spending' : e($w['cause']).' that day').'.'
                .($p->account->kind === AccountKind::Cash ? ' The warning is switched on for this cash account.' : '');

            return [
                'what' => $p->account->name.' may go below '.($zero ? 'zero' : 'your cushion').' on '.Show::monthDay($w['date']),
                'href' => route('cash-flow', ['account' => $p->account->id]),
                'detail' => new HtmlString($detail),
            ];
        }, $projection->warnings());
    }

    /**
     * The emergency-fund gauge's one line (X4): "Emergency fund: 1.7 months of
     * essentials", with the target. Nothing until the gauge has a number.
     *
     * @return list<array{what: string, href: string, detail: string|HtmlString}>
     */
    private function gaugeLine(CarbonImmutable $today): array
    {
        $gauge = $this->gauge->figures($today->format('Y-m-d'));

        if ($gauge->state !== GaugeFigures::READY) {
            return [];
        }

        $detail = match (true) {
            $gauge->targetMonths !== null => 'Target '.Show::count($gauge->targetMonths, 'month'),
            $gauge->targetAmount !== null => new HtmlString('Target <span class="amount">'.e($gauge->targetAmount->format()).'</span>'),
            default => 'No target set',
        };

        return [[
            'what' => 'Emergency fund: '.$gauge->months().' months of essentials',
            'href' => route('gauge'),
            'detail' => $detail,
        ]];
    }
}
