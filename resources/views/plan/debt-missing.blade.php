{{--
    The debts without terms (Keep 0.4; mockup XM24): every debt owed today, its balance and
    its terms or "Add its terms". Shown while any debt has none.
      owed      Planner::owedToday()
--}}
@use('App\Plan\Debt\TermsText')
@php $with = count(array_filter($owed, fn ($c) => $c['terms'] !== null)); @endphp
<section class="panel" aria-labelledby="dp-terms">
    <div class="panel-heading"><div><p class="eyebrow">Debt</p><h2 id="dp-terms">Add each debt's rate and minimum</h2></div></div>
    <p>Keep needs each debt's terms once: its rate, how interest is worked, its minimum payment and its due day. They are on the statement or the loan papers.</p>
    <div class="table-wrap">
        <table class="txn-table stack-table">
            <caption class="visually-hidden">Debts and whether their terms are in</caption>
            <thead><tr><th scope="col">Debt</th><th scope="col" class="numeric">Owed today</th><th scope="col">Terms</th></tr></thead>
            <tbody>
                @foreach ($owed as $c)
                    <tr>
                        <td data-label="Debt"><a href="{{ route('accounts.show', $c['account']) }}">{{ $c['account']->name }}</a></td>
                        <td class="numeric" data-label="Owed today"><span class="amount">{{ $c['owed']->format() }}</span></td>
                        <td data-label="Terms">
                            @if ($c['terms'] === null)
                                <x-change-link href="{{ route('plan.debt.terms', $c['account']) }}">Add its terms<span class="visually-hidden">: {{ $c['account']->name }}</span></x-change-link>
                            @else
                                <span class="muted">{{ TermsText::summary($c['terms']) }}</span> <x-change-link href="{{ route('plan.debt.terms', $c['account']) }}">Change<span class="visually-hidden"> {{ $c['account']->name }}'s terms</span></x-change-link>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p class="muted small">{{ $with }} of {{ count($owed) }} {{ count($owed) === 1 ? 'has' : 'have' }} terms. A debt can be in a plan once its terms are in; a debt can also be left out.</p>
</section>
