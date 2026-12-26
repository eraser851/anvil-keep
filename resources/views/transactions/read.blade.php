{{--
    A transaction as a viewer reads it (Keep 0.7, plan section B): what its form holds, as text.
    Included by transactions.edit, with its data.
--}}
@use('App\Support\Show')
<section class="panel" aria-label="The transaction">
    <div class="stack-lg">
        <p class="muted" data-read-only>You're signed in as a viewer, so you can look at this transaction but not change it.</p>

        @if ($transfer && $peer !== null)
            <div class="notice info" role="note">
                <strong>A transfer {{ $transaction->amount()->isNegative() ? 'to' : 'from' }} {{ $peer->account->name }}</strong>
                Linked with <a href="{{ route('transactions.edit', $peer) }}">{{ $peer->payee }}</a> on {{ Show::shortDay($peer->date) }} ({{ $peer->amount()->formatSigned() }}). It moves money between the two balances and isn't counted as money in or out.
            </div>
        @endif

        <dl class="facts">
            <dt>Account</dt><dd>{{ $transaction->account->name }}</dd>
            <dt>Date</dt><dd>{{ Show::day($transaction->date) }}</dd>
            <dt>{{ $transaction->amount()->isNegative() ? 'Money out' : 'Money in' }}</dt><dd><span class="amount">{{ $transaction->amount()->abs()->format() }}</span></dd>
            <dt>Payee</dt><dd>{{ $transaction->payee }}</dd>
            @unless ($split)
                <dt>Category</dt><dd>{{ $transfer ? 'None: a transfer takes no category' : ($transaction->category?->label() ?? 'Needs a category') }}</dd>
            @endunless
            @if ((string) $transaction->memo !== '')
                <dt>Memo</dt><dd>{{ $transaction->memo }}</dd>
            @endif
            @if ($tagging !== null && $tagging['links']->isNotEmpty())
                <dt>Tax tags</dt><dd>{{ $tagging['links']->pluck('tag.name')->implode(', ') }}</dd>
            @endif
            @if ($tagging !== null && $tagging['year'] !== null)
                <dt>Tax year</dt><dd>{{ $tagging['year']['year'] }}@if ($tagging['year']['moved']), moved from {{ $tagging['year']['date_year'] }}: <q>{{ $tagging['year']['reason'] }}</q>@endif</dd>
            @endif
            @foreach ($tagging['payments'] ?? [] as $payment)
                <dt>Tax payment</dt><dd>{{ $payment->name() }}, for {{ $payment->tax_year }}</dd>
            @endforeach
            @include('transactions.facts', ['transaction' => $transaction, 'tagging' => $tagging])
        </dl>

        @if ($split)
            <div class="table-wrap">
                <table class="split-table stack-table">
                    <caption class="visually-hidden">The split lines</caption>
                    <thead><tr><th scope="col">Category</th><th scope="col">Amount, {{ $transaction->amount()->isNegative() ? 'money out' : 'money in' }}</th><th scope="col">Memo</th><th scope="col">Tax tags</th></tr></thead>
                    <tbody>
                        @foreach ($transaction->splits as $line)
                            <tr>
                                <td data-label="Category">{{ $line->category?->label() ?? 'Needs a category' }}</td>
                                <td class="main-amount" data-label="Amount"><span class="amount">{{ ($transaction->amount()->isNegative() ? $line->amount()->negated() : $line->amount())->format() }}</span></td>
                                <td data-label="Memo">{{ (string) $line->memo !== '' ? $line->memo : 'None' }}</td>
                                <td data-label="Tax tags">{{ ($tagging === null ? null : $tagging['lineLinks']->get($line->id))?->pluck('tag.name')->implode(', ') ?: 'None' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
