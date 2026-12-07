<?php

namespace App\Http\Controllers;

use App\Balances\Balances;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\DebtPlan;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Plan\CashFlow\CashFlow;
use App\Plan\Debt\InterestMethod;
use App\Plan\Debt\MinimumRule;
use App\Plan\Debt\Months;
use App\Plan\Debt\Order;
use App\Plan\Debt\Planner;
use App\Plan\Debt\Schedule;
use App\Plan\Debt\Terms;
use App\Plan\Debt\TermsText;
use App\Plan\Debt\Tracking;
use App\Plan\PlanChart;
use App\Support\DateOnly;
use App\Support\Month;
use App\Support\Show;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Plan › Debt (Keep 0.4, plan section D, decisions X10 to X13; mockups XM22
 * to XM34): the debts and their terms, a plan worked out with the three
 * orders side by side and minimums only as a baseline, the chart of the
 * total owed with its table, your own order moved with buttons, the
 * schedule month by month, keeping a plan and tracking it against the
 * ledger, starting again from today, and the plans kept before. Arithmetic
 * only: nothing here says which order to choose or what to pay.
 */
class DebtController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly Planner $planner,
        private readonly Tracking $tracking,
    ) {}

    /** The Debt tab: the plan being tracked, or a plan to work out. */
    public function index(Request $request): View
    {
        $today = DateOnly::today()->format('Y-m-d');
        $owed = $this->planner->owedToday($today);
        $active = $this->planner->active();

        if ($owed === [] && $active === null) {
            return view('plan.debt-none', ['earlier' => $this->earlier()]);
        }

        if ($active === null) {
            return $this->workspace($request->query(), $today, $owed);
        }

        $schedule = $this->planner->scheduleOf($active);
        $tracked = $this->tracking->of($active, $schedule, $today);

        return view('plan.debt', [
            'today' => $today,
            'plan' => $active,
            'schedule' => $schedule,
            'tracked' => $tracked,
            'missing' => array_values(array_filter($owed, static fn (array $c): bool => $c['terms'] === null)),
            'earlier' => $this->earlier(),
        ]);
    }

    /** A plan to work out, even while another is tracked ("Start again from today"). */
    public function create(Request $request): View
    {
        $today = DateOnly::today()->format('Y-m-d');
        $in = $request->query();
        $from = $request->query('from') === null ? null : DebtPlan::query()->find((int) $request->query('from'));

        if ($from !== null && ! $request->has('shown')) {
            // Start again from today: the old plan's order, extra amount and the debts still owed.
            $in = ['shown' => 1, 'starts_on' => $today, 'extra' => $from->extra()->toPlainString(), 'order' => $from->strategy, 'debts' => $from->debts()->pluck('account_id')->all(), 'own' => $from->debts()->pluck('account_id')->all()];
            $draft = $this->planner->draft($in, $today);

            if ($draft->chosen === []) {
                unset($in['debts'], $in['shown']);
            }
        }

        return $this->workspace($in, $today, $this->planner->owedToday($today), true);
    }

    /** The schedule of the plan being worked out, month by month. */
    public function schedule(Request $request): View|RedirectResponse
    {
        $today = DateOnly::today()->format('Y-m-d');
        $draft = $this->planner->draft($request->query(), $today);
        $schedule = $draft->chosen();

        if ($schedule === null) {
            return redirect()->route('plan.debt.new', $request->query());
        }

        return view('plan.debt-schedule', $this->scheduleView($schedule, $draft->schedules['minimums'], $draft->order) + [
            'draft' => $draft,
            'plan' => null,
            'today' => $today,
        ]);
    }

    /** Keep the plan worked out, to track it. */
    public function store(Request $request): RedirectResponse
    {
        $today = DateOnly::today()->format('Y-m-d');
        $draft = $this->planner->draft($request->input(), $today);

        if (! $draft->canKeep()) {
            return redirect()->route('plan.debt.new', $draft->query())->withErrors($draft->errors === [] ? ['form' => 'There is no debt in this plan to keep.'] : $draft->errors);
        }

        return $this->orBack(function () use ($draft): RedirectResponse {
            $plan = $this->planner->keep($draft);

            return redirect()->route('plan.debt')->with('status', "Kept the plan: {$plan->name}, ".$plan->budget()->format().' a month.')
                ->with('status_detail', 'Tracking begins with '.Month::label(Tracking::firstMonth($plan)).', the first full month after its start.');
        });
    }

    /** A kept plan's schedule: the active one, or one kept before, read-only. */
    public function show(DebtPlan $plan): View
    {
        $schedule = $this->planner->scheduleOf($plan);

        return view('plan.debt-schedule', $this->scheduleView($schedule, $this->planner->minimumsOf($plan), $plan->order()) + [
            'draft' => null,
            'plan' => $plan,
            'today' => DateOnly::today()->format('Y-m-d'),
        ]);
    }

    public function terms(Request $request, Account $account): View
    {
        abort_unless(Planner::isDebtKind($account), 404);
        $terms = $this->planner->termsOf($account);
        $today = DateOnly::today()->format('Y-m-d');

        return view('plan.debt-terms', [
            'account' => $account,
            'terms' => $terms,
            'balance' => app(Balances::class)->on($account, $today) ?? Money::zero(),
            'back' => $request->query('back') === 'account' ? 'account' : 'debt',
            'values' => [
                'apr' => old('apr', $terms === null ? '' : TermsText::typed($terms->aprMilli)),
                'method' => old('method', $terms?->method->value ?? ''),
                'promo_apr' => old('promo_apr', $terms?->promoAprMilli === null ? '' : TermsText::typed($terms->promoAprMilli)),
                'promo_until' => old('promo_until', $terms?->promoUntil ?? ''),
                'can_change' => (bool) old('can_change', $terms?->rateCanChange ?? false),
                'minimum' => old('minimum', $terms?->minimumRule->value ?? ''),
                'amount' => old('amount', $terms?->minimumAmount?->toPlainString() ?? ''),
                'percent' => old('percent', $terms?->minimumPercentMilli === null ? '' : TermsText::typed($terms->minimumPercentMilli)),
                'floor' => old('floor', $terms?->minimumFloor?->toPlainString() ?? ''),
                'due_day' => old('due_day', $terms?->dueDay === null ? '' : (string) $terms->dueDay),
            ],
        ]);
    }

    public function saveTerms(Request $request, Account $account): RedirectResponse
    {
        abort_unless(Planner::isDebtKind($account), 404);
        $errors = [];
        $method = InterestMethod::tryFrom((string) $request->input('method'));
        $rule = MinimumRule::tryFrom((string) $request->input('minimum'));
        $apr = 0;
        $promo = null;
        $until = null;

        if ($method === null) {
            $errors['method'] = 'Choose how interest is worked.';
        } elseif ($method !== InterestMethod::None) {
            $apr = TermsText::parsePercent((string) $request->input('apr'), Terms::MAX_APR_MILLI);

            if ($apr === null) {
                $errors['apr'] = 'Enter the rate a year as a percentage, such as 22.99, with up to three decimals.';
            }

            $promoTyped = trim((string) $request->input('promo_apr'));
            $untilTyped = trim((string) $request->input('promo_until'));

            if ($promoTyped !== '' || $untilTyped !== '') {
                $promo = TermsText::parsePercent($promoTyped, Terms::MAX_APR_MILLI);

                if ($promo === null) {
                    $errors['promo_apr'] = 'Enter the promotional rate as a percentage, such as 0, or leave both promotion fields empty.';
                }

                try {
                    $until = $untilTyped === '' ? null : DateOnly::parse($untilTyped)->format('Y-m-d');
                } catch (InvalidArgumentException) {
                    $until = null;
                }

                if ($until === null) {
                    $errors['promo_until'] = 'Choose the promotion\'s last day, or leave both promotion fields empty.';
                }
            }
        }

        $amount = null;
        $percent = null;
        $floor = null;

        if ($rule === null) {
            $errors['minimum'] = 'Choose how the minimum payment is worked out.';
        } elseif ($rule === MinimumRule::Fixed) {
            $amount = $this->amount((string) $request->input('amount'), 'amount', 'Enter the minimum payment, such as 40.00.', $errors);
        } else {
            $percent = TermsText::parsePercent((string) $request->input('percent'), 100000);

            if ($percent === null) {
                $errors['percent'] = 'Enter the percentage, from 0 to 100, with up to three decimals.';
            }

            $floor = $this->amount((string) $request->input('floor'), 'floor', 'Enter the least it can be, such as 35.00 ($0.00 for none).', $errors);
        }

        $dueTyped = trim((string) $request->input('due_day'));
        $due = null;

        if ($dueTyped !== '') {
            if (preg_match('/^\d{1,2}$/', $dueTyped) !== 1 || (int) $dueTyped < 1 || (int) $dueTyped > 31) {
                $errors['due_day'] = 'Enter the due day, a number from 1 to 31, or leave it empty.';
            } else {
                $due = (int) $dueTyped;
            }
        }

        if ($errors !== []) {
            return back()->withInput()->withErrors($errors);
        }

        $terms = new Terms(
            aprMilli: (int) $apr,
            method: $method,
            minimumRule: $rule,
            promoAprMilli: $promo,
            promoUntil: $promo === null ? null : $until,
            rateCanChange: $method !== InterestMethod::None && $request->boolean('can_change'),
            minimumAmount: $amount,
            minimumPercentMilli: $percent,
            minimumFloor: $floor,
            dueDay: $due,
        );

        return $this->orBack(function () use ($request, $account, $terms): RedirectResponse {
            $this->planner->saveTerms($account, $terms);
            $to = $request->input('back') === 'account' ? redirect()->route('accounts.show', $account) : redirect()->route('plan.debt');

            return $to->with('status', "Saved {$account->name}'s terms: ".TermsText::summary($terms).'.');
        });
    }

    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $in
     * @param  list<array{account: Account, owed: Money, terms: Terms|null}>  $owed
     */
    private function workspace(array $in, string $today, array $owed, bool $explicit = false): View
    {
        $draft = $this->planner->draft($in, $today);
        $active = $this->planner->active();
        $chosen = $draft->chosen();

        return view('plan.debt-new', [
            'today' => $today,
            'draft' => $draft,
            'missing' => array_values(array_filter($owed, static fn (array $c): bool => $c['terms'] === null)),
            'active' => $active,
            'explicit' => $explicit,
            'chart' => $chosen === null ? null : $this->chart($chosen, $draft->schedules['minimums'], $draft->order),
            'names' => array_map(static fn (Account $a): string => $a->name, $draft->accounts()),
            'earlier' => $this->earlier(),
        ]);
    }

    /** @return array<string, mixed> */
    private function scheduleView(Schedule $schedule, Schedule $minimums, Order $order): array
    {
        $names = [];

        foreach ($schedule->debts as $d) {
            $names[$d->key] = $d->name;
        }

        return [
            'schedule' => $schedule,
            'minimums' => $minimums,
            'order' => $order,
            'names' => $names,
            'chart' => $this->chart($schedule, $minimums, $order),
        ];
    }

    /**
     * The total owed at the start and at each month end, the plan chosen as
     * the line and minimums only dotted beside it.
     */
    private function chart(Schedule $schedule, Schedule $minimums, Order $order): array
    {
        $label = Planner::orderLabel($order);
        $start = Money::sum(array_map(static fn ($d): Money => $d->owed, $schedule->debts));
        $count = max(count($schedule->months), count($minimums->months));
        $first = Month::next(Month::of($schedule->starts));
        $points = [['label' => '', 'value' => $start, 'title' => 'At the start: '.$start->format()]];
        $second = [$start];
        $chosenText = [];
        $minimumText = [];

        for ($i = 0; $i < $count; $i++) {
            $month = Month::add($first, $i);
            $a = $schedule->months[$i]->owedAfter ?? Money::zero();
            $b = $minimums->months[$i]->owedAfter ?? Money::zero();
            $points[] = ['label' => '', 'value' => $a, 'title' => Month::label($month).': '.$a->format()];
            $second[] = $b;

            if (isset($schedule->months[$i])) {
                $chosenText[] = self::short($month).' '.$a->format();
            }

            if (isset($minimums->months[$i])) {
                $minimumText[] = self::short($month).' '.$b->format();
            }
        }

        $finding = self::finding($label, $schedule).' '.self::finding('Minimums only', $minimums);
        $desc = 'Total owed at each month end. '.$label.': '.implode('; ', $chosenText).'. Minimums only: '.implode('; ', $minimumText).'.';
        $last = Month::add($first, $count - 1);

        return PlanChart::line($points, null, null, $finding, $desc, ['Start, '.Show::shortDay($schedule->starts), self::short($last)], $second);
    }

    /**
     * What a start date leaves out: "Month 1 is November 2026, the first full
     * month after it. October 25 to 31 is not in the schedule and is not
     * tracked: the plan starts from the balances at the end of the start day,
     * and tracking begins with November 2026."
     */
    public static function gap(string $startsOn): string
    {
        $month = Month::of($startsOn);
        $first = Month::next($month);
        $last = Month::last($month)->format('Y-m-d');
        $text = 'Month 1 is '.Month::label($first).', the first full month after it. ';

        if ($startsOn < $last) {
            $from = DateOnly::parse($startsOn)->addDay();
            $text .= $from->format('F j').' to '.Month::last($month)->format('j').' is not in the schedule and is not tracked: the';
        } else {
            $text .= 'The';
        }

        return $text.' plan starts from the balances at the end of the start day, and tracking begins with '.Month::label($first).'.';
    }

    /**
     * Month 1's first interest worked out, as a worked example: "For example,
     * November 2026's Everyday Cash Mastercard interest: $318.40 × 27.49% ÷
     * 365 × 30 days = 7.193…, so $7.19."
     */
    public static function example(Schedule $schedule): ?string
    {
        $month = $schedule->months[0] ?? null;

        foreach ($month?->lines ?? [] as $key => $line) {
            if (! $line->interest->isPositive()) {
                continue;
            }

            $debt = array_values(array_filter($schedule->debts, static fn ($d): bool => $d->key === $key))[0] ?? null;

            if ($debt === null) {
                return null;
            }

            $days = Months::days($month->month);
            $product = BigInteger::of($line->carriedIn->minor())->multipliedBy($line->aprMilli);
            [$sum, $divisor] = $debt->terms->method === InterestMethod::Daily
                ? [$line->carriedIn->format().' × '.TermsText::percent($line->aprMilli).' ÷ 365 × '.$days.' days', $product->multipliedBy($days)->toBigDecimal()->dividedBy(3_650_000_000, 3, RoundingMode::Down)]
                : [$line->carriedIn->format().' × '.TermsText::percent($line->aprMilli).' ÷ 12', $product->toBigDecimal()->dividedBy(120_000_000, 3, RoundingMode::Down)];
            $exact = $debt->terms->method === InterestMethod::Daily
                ? $product->multipliedBy($days)->mod(3_650_000)->isZero()
                : $product->mod(120_000)->isZero();

            return 'For example, '.Month::label($month->month).'\'s '.$debt->name.' interest: '.$sum.' = '.(string) $divisor.($exact ? '' : '…').', so '.$line->interest->format().'.';
        }

        return null;
    }

    /** "Nov 2026". */
    public static function short(string $month): string
    {
        return Month::first($month)->format('M Y');
    }

    /** "Snowball: debt-free in December 2028, after 26 months." */
    public static function finding(string $label, Schedule $s): string
    {
        if ($s->neverEnds) {
            return $label.': at this payment, never paid off.';
        }

        return $label.': debt-free in '.Month::label((string) $s->debtFreeMonth()).', after '.Show::count((int) $s->monthsToDebtFree(), 'month').'.';
    }

    /** @return Collection<int, DebtPlan> */
    private function earlier()
    {
        return DebtPlan::query()->where('status', DebtPlan::ARCHIVED)->orderByDesc('id')->get();
    }

    /** @param  array<string, string>  $errors */
    private function amount(string $typed, string $field, string $missing, array &$errors): ?Money
    {
        if (trim($typed) === '') {
            $errors[$field] = $missing;

            return null;
        }

        try {
            $amount = AmountParser::parse($typed);
        } catch (AmountException $e) {
            $errors[$field] = $e->getMessage();

            return null;
        }

        if ($amount->isNegative()) {
            $errors[$field] = 'Enter an amount of $0.00 or more.';

            return null;
        }

        return $amount;
    }

    /** For the account page: a debt's terms, its place in the plan tracked and next month's minimum. */
    public static function accountPanel(Account $account, string $today): ?array
    {
        if (! Planner::isDebtKind($account)) {
            return null;
        }

        $planner = app(Planner::class);
        $terms = $planner->termsOf($account);
        $active = $planner->active();
        $inPlan = null;

        if ($active !== null && $active->debts()->where('account_id', $account->id)->exists()) {
            $schedule = $planner->scheduleOf($active);
            $position = array_search($account->id, array_map('intval', $schedule->order()), true);
            $inPlan = ['plan' => $active, 'payoff' => $schedule->payoff[$account->id] ?? null, 'place' => $position === false ? null : $position + 1, 'never' => $schedule->neverEnds];
        }

        return [
            'terms' => $terms,
            'inPlan' => $inPlan,
            'reference' => $terms === null ? null : app(CashFlow::class)->paymentReference($account, $today),
        ];
    }
}
