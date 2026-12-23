@extends('anvil-ui::layouts.app')

{{--
    Taxes › Payments (Keep 0.6, plan section C; Z11, Z12; mockups payments, payments-empty,
    payments-first): for the tax year chosen, by whom each payment was paid to, the target the
    person typed and "paid less your target", a subtraction and nothing more (Keep never
    suggests a target or a due date); the payments, by their own tax year, never their date's
    ("Paid in 2027, for 2026"); copied periods waiting to be recorded; money out tagged as an
    estimated payment that no payment names yet; withholding from tagged paycheck lines (Z11)
    and by month, with the paychecks they are on; one paycheck as it was split; withholding
    typed from a statement, listed apart; and "Copy last year's periods".
      year, years, byPayee (PaymentsYear::byPayee), statements, withholding, notRecorded, copy,
      lastYear, tagNames, exampleTags, empty, statementsInVault (the year's documents linked to a
      Withholding tag: the wage statement)
--}}

@use('App\Support\Show')
@use('App\Money\Money')
@use('App\Taxes\PaymentsYear')
@use('Illuminate\Support\Str')

@section('title', 'Payments for '.$year)
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('partials.status')
        @include('anvil-ui::partials.error-summary', ['title' => 'There is a problem.', 'fields' => ['form' => null]])
        @include('taxes.year-pick', ['route' => 'taxes.payments', 'id' => 'p-year'])

        @if ($empty)
            <x-empty-state illustration="bills" title="No payments recorded for {{ $year }}" viewer="Estimated payments and payments with an extension show here once they are recorded, by the tax year each is for.">
                @if ($copy !== [])
                    Record a payment as you make it, or start from {{ $year - 1 }}'s periods.
                @else
                    Record estimated payments and payments with an extension as you make them, with the tax year each is for.
                @endif
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('taxes.payments.create', ['year' => $year]) }}">Record a payment</x-change-link>
                </x-slot:actions>
            </x-empty-state>
        @else
            <p class="muted small" data-sign-rule>Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total.</p>

            @foreach ($byPayee as $p)
                @php
                    $slug = Str::slug($p['paid_to']);
                    $who = Str::lower($p['paid_to']);
                @endphp
                <section class="panel stack" aria-labelledby="target-{{ $slug }}" data-payee="{{ $p['paid_to'] }}">
                    <div class="panel-heading">
                        <div><p class="eyebrow">{{ $p['paid_to'] }}{{ $p['all_estimated'] ? ', estimated' : '' }}, tax year {{ $year }}</p><h2 id="target-{{ $slug }}">Paid and your target</h2></div>
                        <x-change-link class="button secondary" href="{{ route('taxes.payments.target', ['year' => $year, 'paid_to' => $p['paid_to']]) }}">{{ $p['target'] === null ? 'Type a target' : 'Change the target' }}<span class="visually-hidden">, {{ $who }}</span></x-change-link>
                    </div>
                    <div class="stat-strip">
                        <div><p>Paid for {{ $year }}</p><strong class="amount" data-paid>{{ $p['total']->format() }}</strong></div>
                        <div><p>Your target</p><strong class="amount">{{ $p['target'] === null ? 'Not typed' : Money::ofMinor($p['target']->amount_minor)->format() }}</strong></div>
                        @if ($p['difference'] !== null)
                            <div><p>Paid less your target</p><strong class="amount" data-difference>{{ $p['difference']->format() }}</strong></div>
                        @endif
                    </div>
                    @if ($p['target'] !== null)
                        <p class="muted small">The target is the one you typed{{ $p['target']->note !== null ? ': “'.$p['target']->note.'”' : '' }}. Keep never suggests a target or a due date; the difference is a subtraction, nothing more.</p>
                    @else
                        <p class="muted small">No target typed for {{ $year }}. A target is yours to type, if you have one; Keep never suggests a target or a due date.</p>
                    @endif
                </section>

                <section class="panel stack" aria-labelledby="pay-{{ $slug }}">
                    <div class="panel-heading"><div><p class="eyebrow">{{ Show::count($p['recorded'], 'payment') }} for {{ $year }}{{ $p['waiting'] > 0 ? ', '.Show::count($p['waiting'], 'period').' not recorded yet' : '' }}</p><h2 id="pay-{{ $slug }}">Payments, {{ $who }}</h2></div></div>
                    @if ($p['rows']->isEmpty())
                        <p>No payment to {{ $p['paid_to'] }} recorded for {{ $year }}.</p>
                    @else
                        <div class="table-wrap">
                            <table class="stack-table" data-tax-list="payments">
                                <caption class="visually-hidden">Payments to {{ $p['paid_to'] }} recorded for tax year {{ $year }}</caption>
                                <thead><tr><th scope="col">Period</th><th scope="col">Paid on</th><th scope="col">Due on</th><th scope="col">Paid from</th><th scope="col" class="numeric">Amount</th></tr></thead>
                                <tbody>
                                    @foreach ($p['rows'] as $payment)
                                        @php $now = PaymentsYear::nowShows($payment); @endphp
                                        <tr @if (! $payment->isWaiting()) data-amount-minor="{{ $payment->amount_minor }}" @endif>
                                            <th scope="row" data-label="Period"><x-change-link :text="true" :hint="': '.($payment->isWaiting() ? 'record this payment' : 'change this payment')" href="{{ route('taxes.payments.edit', $payment) }}">{{ $payment->period ?? 'No period given' }}</x-change-link><span class="label-note">{{ $payment->label() }}</span></th>
                                            <td data-label="Paid on">
                                                @if ($payment->paid_on === null)
                                                    <span class="muted">Not recorded yet</span>
                                                @else
                                                    <time datetime="{{ $payment->paid_on->format('Y-m-d') }}">{{ Show::shortDay($payment->paid_on) }}</time>
                                                    @if ((int) $payment->paid_on->format('Y') !== $year)<span class="label-note">Paid in {{ $payment->paid_on->format('Y') }}, for {{ $year }}</span>@endif
                                                @endif
                                            </td>
                                            <td data-label="Due on">
                                                @if ($payment->due_on === null)
                                                    <span class="muted">Not given</span>
                                                @else
                                                    <time datetime="{{ $payment->due_on->format('Y-m-d') }}">{{ Show::shortDay($payment->due_on) }}</time><span class="label-note">Typed by you</span>
                                                @endif
                                            </td>
                                            <td data-label="Paid from">
                                                @if ($payment->transaction !== null)
                                                    <a href="{{ route('transactions.edit', $payment->transaction) }}">{{ $payment->transaction->account->name }}</a>@if ($payment->transaction_split_id !== null)<span class="label-note">A split line</span>@endif
                                                    @if ($now !== null)<span class="label-note">The linked {{ $payment->transaction_split_id !== null ? 'line' : 'transaction' }} now shows {{ $now->format() }} out</span>@endif
                                                @else
                                                    <span class="muted">Not linked</span>
                                                @endif
                                            </td>
                                            <td class="numeric" data-label="Amount">
                                                @if ($payment->isWaiting())
                                                    <x-change-link href="{{ route('taxes.payments.edit', $payment) }}">Record the payment<span class="visually-hidden">: {{ $payment->period }}</span></x-change-link>
                                                @else
                                                    <span class="amount">{{ $payment->amount()->format() }}</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot><tr class="total-row"><th scope="row">For {{ $year }}</th><td></td><td></td><td></td><td class="numeric" data-label="Total"><span class="amount" data-list-total>{{ $p['total']->format() }}</span></td></tr></tfoot>
                            </table>
                        </div>
                        @php $late = $p['rows']->filter(fn ($r) => $r->paid_on !== null && (int) $r->paid_on->format('Y') !== $year)->values(); @endphp
                        @if ($late->isNotEmpty())
                            <p class="muted small">A payment's tax year is its own field, not its date. {{ $late->count() === 1 ? 'The payment of '.Show::shortDay($late->first()->paid_on).' is' : 'The payments of '.Show::list($late->map(fn ($r) => Show::shortDay($r->paid_on))->all()).' are' }} for {{ $year }}, so {{ $late->count() === 1 ? 'it counts' : 'they count' }} here: {{ $p['in_year']->format() }} paid in {{ $year }}, {{ Show::list(array_map(fn ($e) => $e['total']->format().' in '.$e['when'], $p['elsewhere'])) }}. This is the one place Keep doesn't go by the date.</p>
                        @else
                            <p class="muted small">A payment's tax year is its own field, not its date: a January payment for the year before counts in the year before. This is the one place Keep doesn't go by the date.</p>
                        @endif
                    @endif
                </section>
            @endforeach

            <div class="cluster">
                <x-change-link class="button primary" href="{{ route('taxes.payments.create', ['year' => $year]) }}">Record a payment</x-change-link>
            </div>

            @if ($notRecorded->isNotEmpty())
                <section class="panel stack" aria-labelledby="p-tagged">
                    <div class="panel-heading"><div><p class="eyebrow">Tagged as an estimated payment</p><h2 id="p-tagged">Not recorded as a payment yet</h2><p class="muted small">Money out with an Estimated payment tag in {{ $year }} that no payment names.@can('change-household') Recording one fills in its date and amount.@endcan</p></div></div>
                    <ul class="stack-sm">
                        @foreach ($notRecorded as $item)
                            <li><a href="{{ route('transactions.edit', $item->transaction_id) }}">{{ $item->payee }}</a>, <time datetime="{{ $item->date }}">{{ Show::shortDay($item->date) }}</time>, {{ Money::ofMinor(-$item->amount_minor)->format() }} ({{ $tagNames[$item->tax_tag_id] ?? '' }})@if ($item->moved_from !== null), moved from {{ $item->moved_from }}@endif. <x-change-link href="{{ route('taxes.payments.create', $item->line_id !== null ? ['year' => $year, 'line' => $item->line_id] : ['year' => $year, 'transaction' => $item->transaction_id]) }}">Record as a payment<span class="visually-hidden">: {{ $item->payee }}, {{ Show::shortDay($item->date) }}</span></x-change-link></li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <div class="grid-2">
                <section class="panel stack" aria-labelledby="p-wh">
                    <div class="panel-heading"><div><p class="eyebrow">From {{ Show::count(count($withholding['paychecks']), 'paycheck') }}' tagged lines</p><h2 id="p-wh">Withholding</h2></div></div>
                    @if ($withholding['items']->isEmpty())
                        <p>No line with a Withholding tag counts in {{ $year }}.{{ Gate::allows('change-household') ? ' Split a paycheck on its page and tag its withholding lines.' : '' }}</p>
                    @else
                        <dl class="facts facts-figures">
                            @foreach ($withholding['by_tag'] as $w)
                                <dt>Tagged {{ $w['tag']->name }} ({{ number_format($w['count']) }})</dt>
                                <dd><a class="amount" href="{{ route('taxes.tags.show', [$w['tag'], 'year' => $year]) }}">{{ $w['total']->format() }}<span class="visually-hidden">: the lines tagged {{ $w['tag']->name }}</span></a></dd>
                            @endforeach
                            <dt>Gross pay on the same paychecks</dt>
                            <dd><a class="amount" href="{{ route('taxes.payments.paychecks', ['year' => $year]) }}" data-total="gross">{{ $withholding['gross']->format() }}<span class="visually-hidden">: the paychecks</span></a></dd>
                        </dl>
                        <p class="muted small">Only lines that carry a Withholding tag count. Other lines on the same paychecks, such as Social Security, Medicare or a premium, carry no Withholding tag, so they are in no total here. Your wage statement is the record{{ $statementsInVault->isEmpty() ? '' : ': ' }}@foreach ($statementsInVault as $document)<a href="{{ route('taxes.documents.show', $document) }}">{{ $document->title }}</a>{{ $loop->last ? '' : ', ' }}@endforeach.</p>
                    @endif
                    @can('change-household')
                        <p class="muted small"><a href="{{ route('taxes.payments.create', ['year' => $year, 'statement' => 1]) }}">Type withholding from a statement</a> by hand.</p>
                    @endcan
                    @if ($statements['rows']->isNotEmpty())
                        <h3 id="p-statement">Typed from a statement</h3>
                        <p class="muted small">Listed apart, in no total with the tagged lines, so nothing counts twice.</p>
                        <div class="table-wrap">
                            <table class="stack-table" data-tax-list="statements">
                                <caption class="visually-hidden">Withholding typed from a statement for {{ $year }}</caption>
                                <thead><tr><th scope="col">Paid to</th><th scope="col">Note</th><th scope="col" class="numeric">Amount</th></tr></thead>
                                <tbody>
                                    @foreach ($statements['rows'] as $s)
                                        <tr data-amount-minor="{{ $s->amount_minor }}"><th scope="row" data-label="Paid to"><x-change-link :text="true" hint=": change it" href="{{ route('taxes.payments.edit', $s) }}">{{ $s->paid_to }}</x-change-link></th><td data-label="Note">{{ $s->note }}</td><td class="numeric" data-label="Amount"><span class="amount">{{ $s->amount()->format() }}</span></td></tr>
                                    @endforeach
                                </tbody>
                                <tfoot><tr class="total-row"><th scope="row">Typed from a statement</th><td></td><td class="numeric" data-label="Total"><span class="amount" data-list-total>{{ $statements['total']->format() }}</span></td></tr></tfoot>
                            </table>
                        </div>
                    @endif
                </section>

                @if ($withholding['by_month'] !== [])
                    @php
                        $counts = array_count_values(array_column($withholding['by_month'], 'paychecks'));
                        arsort($counts);
                        $usual = array_key_first($counts);
                        $odd = collect($withholding['by_month'])->filter(fn ($m) => $m['paychecks'] !== $usual)->groupBy('paychecks');
                    @endphp
                    <section class="panel stack" aria-labelledby="p-month">
                        <div class="panel-heading"><div><p class="eyebrow">Every Withholding tag together</p><h2 id="p-month">Withholding by month</h2>
                            @foreach ($odd as $n => $months)
                                <p class="muted small">{{ Show::list($months->map(fn ($m) => \Carbon\CarbonImmutable::parse($m['month'].'-01')->format('F'))->all()) }} {{ $months->count() === 1 ? 'had' : 'each had' }} {{ Show::count((int) $n, 'paycheck') }}.</p>
                            @endforeach
                        </div></div>
                        <div class="table-wrap">
                            <table class="stack-table" data-tax-list="by-month">
                                <caption class="visually-hidden">Withholding by month in {{ $year }}</caption>
                                <thead><tr><th scope="col">Month</th><th scope="col" class="numeric">Withheld</th></tr></thead>
                                <tbody>
                                    @foreach ($withholding['by_month'] as $m)
                                        <tr data-amount-minor="{{ $m['total']->minor() }}"><th scope="row">{{ \Carbon\CarbonImmutable::parse($m['month'].'-01')->format('F Y') }}</th><td class="numeric" data-label="Withheld"><span class="amount">{{ $m['total']->format() }}</span></td></tr>
                                    @endforeach
                                </tbody>
                                <tfoot><tr class="total-row"><th scope="row">Withheld in all</th><td class="numeric" data-label="Total"><span class="amount" data-list-total>{{ $withholding['total']->format() }}</span></td></tr></tfoot>
                            </table>
                        </div>
                    </section>
                @endif
            </div>

            @if ($withholding['example'] !== null)
                @php $ex = $withholding['example']; @endphp
                <section class="panel stack" aria-labelledby="p-split">
                    <div class="panel-heading"><div><p class="eyebrow">As you split it, {{ Show::shortDay($ex->date) }}</p><h2 id="p-split">One paycheck, {{ $ex->amount()->format() }} deposited</h2><p class="muted small">On the transaction's page, with Keep's own signs: gross pay is money in, each line taken from it a minus. Only the lines with a Withholding tag count above.</p></div></div>
                    <div class="table-wrap">
                        <table class="stack-table">
                            <caption class="visually-hidden">The lines of one paycheck, with the tax tags on each</caption>
                            <thead><tr><th scope="col">Line</th><th scope="col">Category</th><th scope="col">Tax tag</th><th scope="col" class="numeric">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($ex->splits->sortBy('position') as $line)
                                    @php $names = $exampleTags->get($line->id, collect())->map(fn ($l) => $l->tag->name)->all(); @endphp
                                    <tr>
                                        <th scope="row">{{ $line->memo ?? 'Line '.$line->position }}</th>
                                        <td data-label="Category">{{ $line->category?->label() ?? 'Needs a category' }}</td>
                                        <td data-label="Tax tag">@if ($names === [])<span class="muted">None</span>@else{{ implode(', ', $names) }}@endif</td>
                                        <td class="numeric" data-label="Amount"><span class="amount">{{ $line->amount()->formatSigned() }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr class="total-row"><th scope="row">Deposited</th><td></td><td></td><td class="numeric" data-label="Deposited"><span class="amount">{{ $ex->amount()->formatSigned() }}</span></td></tr></tfoot>
                        </table>
                    </div>
                    <p><a href="{{ route('transactions.edit', $ex) }}">Open this paycheck</a></p>
                </section>
            @endif
        @endif

        @if ($copy !== [])
            @can('change-household')
            <section class="panel stack" aria-labelledby="copy">
                <div class="panel-heading"><div><p class="eyebrow">From {{ $year - 1 }}</p><h2 id="copy">Copy last year's periods</h2></div></div>
                <p>Makes the same period labels for {{ $year }}, with any due date you typed moved one year later, for you to check. Keep holds no calendar of tax due dates: dates vary, and move when they fall on a weekend.</p>
                <div class="table-wrap">
                    <table class="stack-table">
                        <caption class="visually-hidden">{{ $year - 1 }}'s periods and the {{ $year }} periods they would make</caption>
                        <thead><tr><th scope="col">Period</th><th scope="col">Due on in {{ $year - 1 }}'s record</th><th scope="col">Due on, a year later</th></tr></thead>
                        <tbody>
                            @foreach ($copy as $row)
                                <tr>
                                    <th scope="row">{{ $row['from']->period ?? 'No period given' }}<span class="label-note">{{ $row['from']->label() }}</span></th>
                                    <td data-label="Due on in {{ $year - 1 }}">@if ($row['from']->due_on === null)<span class="muted">Not given</span>@else<time datetime="{{ $row['from']->due_on->format('Y-m-d') }}">{{ Show::shortDay($row['from']->due_on) }}</time>@endif</td>
                                    <td data-label="Due on, a year later">@if ($row['due_on'] === null)<span class="muted">Not given</span>@else<time datetime="{{ $row['due_on'] }}">{{ Show::shortDay($row['due_on']) }}</time><span class="label-note">Check it</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <form method="post" action="{{ route('taxes.payments.copy') }}" class="form-actions">
                    @csrf
                    <input type="hidden" name="year" value="{{ $year }}">
                    <button type="submit" class="button secondary">Copy {{ count($copy) === 1 ? 'this period' : 'these '.count($copy).' periods' }}</button>
                </form>
                <p class="muted small">Copied periods have no amount and no date paid until you record the payment.</p>
            </section>
            @endcan
        @endif
    </div>
@endsection
