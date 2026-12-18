<?php

namespace App\Http\Controllers;

use App\History\Describe;
use App\History\History;
use App\Http\Controllers\Concerns\PicksTaxYear;
use App\Models\TaxDocument;
use App\Models\TaxPayment;
use App\Models\TaxTag;
use App\Models\TaxTagLink;
use App\Models\TaxTarget;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Show;
use App\Taxes\FieldRefused;
use App\Taxes\PaymentService;
use App\Taxes\PaymentsYear;
use App\Taxes\TagPurpose;
use App\Taxes\TaxYears;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as ValidationRule;

/**
 * Taxes › Payments (Keep 0.6, plan section C; Z11, Z12; mockups payments,
 * payments-empty, payments-first, payment-record, payment-mismatch): the
 * payments recorded for a tax year by whom they were paid to, each payee's
 * target and "paid less your target" (a subtraction, never advice: Keep
 * suggests no target and no due date), withholding from tagged paycheck
 * lines and by month, one paycheck as it was split, withholding typed from a
 * statement, and "Copy last year's periods". A payment is recorded, changed
 * and removed here; linked to the transaction or split line that paid it,
 * its amount must equal that item's money out.
 */
class TaxPaymentController extends Controller
{
    use PicksTaxYear;

    public function __construct(
        private readonly PaymentService $service,
        private readonly PaymentsYear $payments,
    ) {}

    public function index(Request $request): View
    {
        [$year, $years] = $this->taxYear($request);
        $byPayee = $this->payments->byPayee($year);
        $statements = $this->payments->fromStatements($year);
        $withholding = $this->payments->withholding($year);
        $notRecorded = $this->payments->notRecorded($year);
        $lastYear = TaxPayment::query()->where('tax_year', $year - 1)->where('from_statement', false)->exists();

        return view('taxes.payments', [
            'year' => $year,
            'years' => $years,
            'byPayee' => $byPayee,
            'statements' => $statements,
            'withholding' => $withholding,
            'notRecorded' => $notRecorded,
            'copy' => $lastYear ? $this->service->periodsToCopy($year) : [],
            'lastYear' => $lastYear,
            'tagNames' => TaxTag::query()->pluck('name', 'id'),
            'exampleTags' => $withholding['example'] === null ? collect() : TaxTagLink::query()->with('tag')->whereIn('transaction_split_id', $withholding['example']->splits->pluck('id'))->get()->groupBy('transaction_split_id'),
            'statementsInVault' => TaxDocument::query()->kept()->where('tax_year', $year)->whereHas('links', fn ($q) => $q->whereIn('tax_tag_id', TaxTag::query()->where('purpose', TagPurpose::Withholding->value)->pluck('id')))->orderBy('id')->get(),
            'empty' => $byPayee === [] && $statements['rows']->isEmpty() && $withholding['items']->isEmpty() && $notRecorded->isEmpty(),
        ]);
    }

    /** The paychecks behind withholding (the list "Gross pay on the same paychecks" links to). */
    public function paychecks(Request $request): View
    {
        [$year, $years] = $this->taxYear($request);

        return view('taxes.paychecks', ['year' => $year, 'years' => $years, 'withholding' => $this->payments->withholding($year)]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        [$year] = $this->taxYear($request);
        $paidBy = $this->paidBy($request->query('transaction'), $request->query('line'));

        if ($paidBy instanceof RedirectResponse) {
            return $paidBy;
        }

        $statement = $request->query('statement') !== null;

        return view('taxes.payment-form', $this->form(null, $paidBy, $year, $statement));
    }

    public function store(Request $request): RedirectResponse
    {
        $paidBy = $this->paidBy($request->input('transaction'), $request->input('line'));

        if ($paidBy instanceof RedirectResponse) {
            return $paidBy;
        }

        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->refusing(function () use ($values, $paidBy): RedirectResponse {
            $payment = $this->service->record($values, $paidBy);

            return redirect()->route('taxes.payments', ['year' => $payment->tax_year])
                ->with('status', ($payment->from_statement ? 'Typed from a statement: ' : 'Recorded the payment ').$payment->name().', '.$payment->amount()?->format().'.')
                ->with('status_detail', $payment->from_statement ? 'It is listed apart under Withholding, in no total with the tagged lines.' : 'It counts in '.$payment->tax_year.', its own tax year, whatever its date.');
        });
    }

    public function edit(Request $request, TaxPayment $payment): View|RedirectResponse
    {
        $paidBy = $this->paidBy($request->query('transaction'), $request->query('line'));

        if ($paidBy instanceof RedirectResponse) {
            return $paidBy;
        }

        return view('taxes.payment-form', $this->form($payment, $paidBy ?? $payment->line ?? $payment->transaction, $payment->tax_year, $payment->from_statement));
    }

    public function update(Request $request, TaxPayment $payment): RedirectResponse
    {
        $paidBy = $this->paidBy($request->input('transaction'), $request->input('line'));

        if ($paidBy instanceof RedirectResponse) {
            return $paidBy;
        }

        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        $unlink = $request->boolean('unlink');

        return $this->refusing(function () use ($payment, $values, $paidBy, $unlink): RedirectResponse {
            $waiting = $payment->isWaiting();
            $this->service->update($payment, $values, $unlink ? null : $paidBy, $unlink);

            return redirect()->route('taxes.payments', ['year' => $payment->tax_year])
                ->with('status', ($waiting ? 'Recorded the payment ' : 'Saved the payment ').$payment->name().'.');
        });
    }

    public function destroy(TaxPayment $payment): RedirectResponse
    {
        $year = $payment->tax_year;
        $name = $payment->name();
        $this->service->remove($payment);

        return redirect()->route('taxes.payments', ['year' => $year])->with('status', "Removed {$name}.")
            ->with('status_detail', 'The history keeps it. A transaction it was linked to is unchanged.');
    }

    /** "Copy last year's periods" (Z12): the periods, with due dates a year later, for the person to check. */
    public function copy(Request $request): RedirectResponse
    {
        $year = TaxYears::chosen($request->input('year'), (int) DateOnly::today()->format('Y'));
        $made = $this->service->copyPeriods($year);

        return redirect()->route('taxes.payments', ['year' => $year])
            ->with('status', $made === 0 ? 'Nothing to copy: '.$year.' already has every period of '.($year - 1).'.' : 'Copied '.Show::count($made, 'period').' from '.($year - 1).'.')
            ->with('status_detail', $made === 0 ? null : 'Check each due date: Keep holds no calendar of tax due dates. Record each payment as you make it.');
    }

    public function target(Request $request): View
    {
        [$year] = $this->taxYear($request);
        $asked = $request->query('paid_to');
        $paidTo = is_string($asked) && trim($asked) !== '' ? mb_substr(trim($asked), 0, 50) : 'Federal';
        $target = TaxTarget::query()->where('tax_year', $year)->where('paid_to', $paidTo)->first();

        return view('taxes.target-form', [
            'year' => $year,
            'paidTo' => $paidTo,
            'target' => $target,
            'history' => $target === null ? [] : Describe::entries(History::of('tax_target', $target->id)),
            'values' => [
                'amount' => old('amount', $target === null ? '' : Money::ofMinor($target->amount_minor)->toPlainString()),
                'note' => old('note', (string) $target?->note),
            ],
        ]);
    }

    public function saveTarget(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:1900,2200'],
            'paid_to' => ['required', 'string', 'max:50'],
            'amount' => ['required', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['amount.required' => 'Enter your target.']);

        return $this->refusing(function () use ($data): RedirectResponse {
            $amount = AmountParser::parse((string) $data['amount']);
            $this->service->setTarget((int) $data['year'], (string) $data['paid_to'], $amount, $data['note'] ?? null);

            return redirect()->route('taxes.payments', ['year' => $data['year']])->with('status', 'Saved your target for '.$data['year'].', '.$data['paid_to'].': '.$amount->format().'.');
        });
    }

    public function removeTarget(TaxTarget $target): RedirectResponse
    {
        $year = $target->tax_year;
        $this->service->removeTarget($target);

        return redirect()->route('taxes.payments', ['year' => $year])->with('status', 'Took away your target for '.$year.', '.$target->paid_to.'.');
    }

    /**
     * The form's figures: a new payment (from a tagged transaction, with its
     * date and amount filled in), a payment to change, or a copied period to record.
     *
     * @return array<string, mixed>
     */
    private function form(?TaxPayment $payment, Transaction|TransactionSplit|null $paidBy, int $year, bool $statement): array
    {
        $transaction = $paidBy instanceof TransactionSplit ? $paidBy->transaction : $paidBy;
        $out = $paidBy?->amount()->negated();
        $links = $transaction === null ? collect() : TaxTagLink::query()->with(['tag', 'rule', 'category'])
            ->when($paidBy instanceof TransactionSplit, fn ($q) => $q->where('transaction_split_id', $paidBy->id), fn ($q) => $q->where('transaction_id', $transaction->id))->get();
        $current = (int) DateOnly::today()->format('Y');
        $choices = array_values(array_unique([...range(max($year, $current) + 1, min($year, $current) - 2), $year]));
        rsort($choices);
        $fresh = $payment === null || $payment->isWaiting();

        return [
            'payment' => $payment,
            'paidBy' => $paidBy,
            'transaction' => $transaction,
            'out' => $out,
            'links' => $links,
            'statement' => $statement,
            'years' => $choices,
            'payees' => array_values(array_unique([...TaxPayment::PAYEES, ...($payment === null ? [] : [$payment->paid_to])])),
            'kinds' => TaxPayment::KINDS,
            'documents' => TaxDocument::query()->kept()->orderByDesc('tax_year')->orderBy('id')->get(),
            'history' => $payment === null ? [] : Describe::entries(History::of('tax_payment', $payment->id)),
            'values' => [
                'year' => (int) old('year', $payment?->tax_year ?? $year),
                'paid_to' => old('paid_to', $payment?->paid_to ?? 'Federal'),
                'kind' => old('kind', $payment?->kind ?? TaxPayment::ESTIMATED),
                'period' => old('period', (string) $payment?->period),
                'due_on' => old('due_on', $payment?->due_on?->format('Y-m-d') ?? ''),
                'paid_on' => old('paid_on', $payment?->paid_on?->format('Y-m-d') ?? ($fresh && $transaction !== null ? $transaction->date->format('Y-m-d') : '')),
                'amount' => old('amount', $payment?->amount()?->toPlainString() ?? ($fresh && $out !== null ? $out->toPlainString() : '')),
                'note' => old('note', (string) $payment?->note),
                'document' => old('document', $payment?->tax_document_id),
            ],
        ];
    }

    /**
     * The transaction or line a payment is recorded from, by its id: one
     * that exists, or back to the Payments tab.
     */
    private function paidBy(mixed $transaction, mixed $line): Transaction|TransactionSplit|RedirectResponse|null
    {
        if (is_scalar($line) && ctype_digit((string) $line)) {
            return TransactionSplit::query()->with('transaction.account')->find((int) $line)
                ?? redirect()->route('taxes.payments')->withErrors(['form' => 'That split line no longer exists.']);
        }

        if (is_scalar($transaction) && ctype_digit((string) $transaction)) {
            return Transaction::query()->with('account')->find((int) $transaction)
                ?? redirect()->route('taxes.payments')->withErrors(['form' => 'That transaction no longer exists.']);
        }

        return null;
    }

    /** @return array<string, mixed>|RedirectResponse */
    private function validated(Request $request): array|RedirectResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:1900,2200'],
            'paid_to' => ['required', 'string', 'max:50'],
            'kind' => ['required', ValidationRule::in(array_keys(TaxPayment::KINDS))],
            'period' => ['nullable', 'string', 'max:100'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'amount' => ['required', 'string', 'max:40'],
            'from_statement' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'document' => ['nullable', 'integer'],
        ], [
            'year.required' => 'Choose the tax year it is for.',
            'year.integer' => 'Choose the tax year it is for.',
            'year.between' => 'Choose the tax year it is for.',
            'paid_to.required' => 'Choose who it was paid to.',
            'kind.required' => 'Choose the kind of payment.',
            'kind.in' => 'Choose the kind of payment.',
            'due_on.date_format' => 'Enter the due date as a date, or leave it empty.',
            'paid_on.date_format' => 'Enter the date it was paid.',
            'amount.required' => 'Enter the amount paid.',
        ]);

        try {
            $amount = AmountParser::parse((string) $data['amount']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return [
            'tax_year' => (int) $data['year'],
            'paid_to' => (string) $data['paid_to'],
            'kind' => (string) $data['kind'],
            'period' => $data['period'] ?? null,
            'due_on' => $data['due_on'] ?? null,
            'paid_on' => $data['paid_on'] ?? null,
            'amount' => $amount,
            'from_statement' => (bool) ($data['from_statement'] ?? false),
            'note' => $data['note'] ?? null,
            'document' => isset($data['document']) ? (int) $data['document'] : null,
        ];
    }

    /**
     * @param  Closure(): RedirectResponse  $action
     */
    private function refusing(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (FieldRefused $e) {
            return back()->withInput()->withErrors([$e->field => $e->getMessage()]);
        } catch (KeepException|AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }
    }
}
