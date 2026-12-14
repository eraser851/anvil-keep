<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Invest\DisplayOrder;
use App\Invest\Prices;
use App\Invest\Securities;
use App\Models\Security;
use App\Money\AmountException;
use App\Money\Price;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Plan › Investments › Prices (Keep 0.5, plan section F and step 9, mockups
 * YM33 and YM34): each security's latest price with its day and where it came
 * from, one security's prices with the month ends that have none, and a price
 * typed by hand: added, changed or removed, one per security per day, exact to
 * 12 decimal places. Files come in through PriceImportController. Keep never
 * looks a price up.
 */
class PriceController extends Controller
{
    use RefusesPlainly;

    public function __construct(private readonly Prices $prices) {}

    public function index(Request $request): View
    {
        $securities = DisplayOrder::securities(Security::query()->get());
        $latest = $this->prices->latest();
        $chosen = ctype_digit((string) $request->query('security')) ? $securities->firstWhere('id', (int) $request->query('security')) : null;
        $chosen ??= $securities->first(fn (Security $s): bool => isset($latest[$s->id]));

        return view('investments.prices.index', [
            'securities' => $securities,
            'latest' => $latest,
            'chosen' => $chosen,
            'history' => $chosen === null ? [] : self::historyRows($this->prices->of($chosen->id)),
            'anyPrice' => $latest !== [],
            // A price by hand offers the securities not retired (Keep 0.5, step 11); the lists above show them all.
            'choosable' => app(Securities::class)->choosable(),
            'today' => DateOnly::today()->format('Y-m-d'),
        ]);
    }

    /** A price typed by hand. */
    public function store(Request $request): RedirectResponse
    {
        [$security, $date, $price] = $this->validated($request, true);

        return $this->orBack(function () use ($security, $date, $price): RedirectResponse {
            $this->prices->add($security->id, $date, $price);

            return redirect()->route('plan.investments.prices', ['security' => $security->id])
                ->with('status', sprintf('Added %s for %s on %s.', $price->format(), Securities::symbolOn($security->id, $date), Show::shortDay($date)));
        }, 'date');
    }

    public function edit(int $price): View
    {
        $row = $this->found($price);
        $security = Security::query()->findOrFail((int) $row->security_id);

        return view('investments.prices.edit', [
            'row' => $row,
            'security' => $security,
            'price' => Price::of((string) $row->price),
            'date' => substr((string) $row->date, 0, 10),
        ]);
    }

    public function update(Request $request, int $price): RedirectResponse
    {
        $row = $this->found($price);
        [, $date, $value] = $this->validated($request, false);

        return $this->orBack(function () use ($row, $date, $value): RedirectResponse {
            $this->prices->change((int) $row->id, $date, $value);

            return redirect()->route('plan.investments.prices', ['security' => (int) $row->security_id])
                ->with('status', sprintf('Saved the price of %s on %s: %s.', Securities::symbolOn((int) $row->security_id, $date), Show::shortDay($date), $value->format()));
        }, 'date');
    }

    public function destroy(int $price): RedirectResponse
    {
        $row = $this->found($price);

        return $this->orBack(function () use ($row): RedirectResponse {
            $this->prices->remove((int) $row->id);
            $date = substr((string) $row->date, 0, 10);

            return redirect()->route('plan.investments.prices', ['security' => (int) $row->security_id])
                ->with('status', sprintf('Removed the price of %s on %s.', Securities::symbolOn((int) $row->security_id, $date), Show::shortDay($date)))
                ->with('status_detail', 'A day valued after it now uses the price before it, if there is one. The change history keeps a record.');
        });
    }

    /**
     * The security (when adding), the day and the price, each refusal under its own field.
     *
     * @return array{0: Security|null, 1: string, 2: Price}
     */
    private function validated(Request $request, bool $withSecurity): array
    {
        $errors = [];
        $security = null;

        if ($withSecurity) {
            $id = trim((string) $request->input('security', ''));
            $security = ctype_digit($id) ? Security::query()->find((int) $id) : null;

            if ($security === null) {
                $errors['security'] = 'Choose a security or coin.';
            }
        }

        $date = trim((string) $request->input('date', ''));
        try {
            $date = $date === '' ? null : DateOnly::text($date);
        } catch (InvalidArgumentException) {
            $date = null;
        }
        if ($date === null) {
            $errors['date'] = 'Enter the day of the price.';
        }

        $typed = str_replace([',', ' ', '$', "\u{00A0}"], '', trim((string) $request->input('price', '')));
        $price = null;

        if ($typed === '') {
            $errors['price'] = 'Enter the price, such as 28.62.';
        } else {
            try {
                $price = Price::of($typed);
            } catch (AmountException $e) {
                $errors['price'] = $e->getMessage();
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$security, (string) $date, $price];
    }

    private function found(int $price): object
    {
        try {
            return $this->prices->find($price);
        } catch (KeepException) {
            abort(404);
        }
    }

    /**
     * One security's prices, oldest first, with a row for each month end from
     * its first price to its last whose month has no price: a day valued then
     * uses the latest price before it (plan section F).
     *
     * @param  list<array{id: int, date: string, price: Price, source: string}>  $prices
     * @return list<array{date: string, price: Price|null, source: string|null, id: int|null, uses: string|null}>
     */
    private static function historyRows(array $prices): array
    {
        if ($prices === []) {
            return [];
        }

        $months = [];
        foreach ($prices as $p) {
            $months[substr($p['date'], 0, 7)] = true;
        }

        $rows = [];
        foreach ($prices as $p) {
            $rows[$p['date'].'|1'] = ['date' => $p['date'], 'price' => $p['price'], 'source' => $p['source'], 'id' => $p['id'], 'uses' => null];
        }

        $month = DateOnly::parse($prices[0]['date'])->startOfMonth();
        $last = DateOnly::parse($prices[count($prices) - 1]['date'])->startOfMonth();

        for (; $month <= $last; $month = $month->addMonthNoOverflow()) {
            if (isset($months[$month->format('Y-m')])) {
                continue;
            }

            $end = $month->endOfMonth()->format('Y-m-d');
            $before = null;
            foreach ($prices as $p) {
                if ($p['date'] <= $end) {
                    $before = $p['date'];
                }
            }

            $rows[$end.'|0'] = ['date' => $end, 'price' => null, 'source' => null, 'id' => null, 'uses' => $before];
        }

        ksort($rows, SORT_STRING);

        return array_values($rows);
    }
}
