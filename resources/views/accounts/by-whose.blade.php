{{--
    Accounts in a household of more than one (Keep 0.7, plan section B, H6; mockups accounts-whose
    and accounts-whose-luis): whose each account is, one choice's accounts with their total, and for
    Everyone each choice's total. A household of one keeps the list by kind.
      groups         list of App\Balances\BalanceGroup, the choice's
      totals         each choice's total, Everyone last; empty unless Everyone is chosen
      whose, whoseChoices, today, hasInvestments
--}}
@use('App\Support\Show')
@php
    $rows = collect($groups)->flatMap(fn ($group) => $group->accounts);
    $names = collect($whoseChoices)->pluck('label', 'key');
    $figures = [2 => 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'][count($totals)] ?? count($totals);
@endphp
<p class="lead">{{ $whose->isEveryone() ? 'Every account in the household' : Str::ucfirst($whose->accountsOf()) }}, on <time datetime="{{ Show::iso($today) }}">{{ Show::day($today) }}</time>. {{ $whose->isEveryone() ? '“Whose” says where an account is counted when you choose a person; everyone in the household can see every account.' : $whose->elsewhere() }}</p>

@include('partials.whose', ['route' => 'accounts.index', 'say' => false])

@if ($totals !== [])
    <div class="stat-strip">
        @foreach ($totals as $total)
            <div><p>{{ $total['whose']->label }}</p><strong class="amount">{{ $total['total']->format() }}</strong></div>
        @endforeach
    </div>
@endif

<section class="panel" aria-labelledby="list-title">
    <div class="panel-heading"><div><p class="eyebrow">{{ Show::count($rows->count(), 'account') }}</p><h2 id="list-title">{{ $whose->label }}</h2>@if ($totals !== [])<p class="muted small">Everyone is Shared plus each person's own; the {{ $figures }} figures above add up exactly.</p>@endif</div></div>
    @if ($rows->isEmpty())
        <p>{{ $whose->userId === null ? 'No account is shared.' : $whose->label.' has no accounts of their own.' }} {{ Gate::allows('change-household') ? 'You can choose whose an account is where you edit it.' : '' }}</p>
    @else
        <div class="table-wrap" role="region" aria-labelledby="list-cap" tabindex="0">
            <table class="txn-table stack-table">
                <caption id="list-cap" class="visually-hidden">{{ $whose->isEveryone() ? 'Every account with whose it is and its balance' : Str::ucfirst($whose->accountsOf()) }}</caption>
                <thead><tr><th scope="col">Account</th><th scope="col">Whose</th><th scope="col">Kind</th><th scope="col" class="numeric">Balance</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php $account = $row['account']; @endphp
                        <tr>
                            <th scope="row"><a href="{{ route('accounts.show', $account) }}">{{ $account->name }}</a><span class="label-note">{{ implode(' · ', array_filter([$account->institution, $account->last_four === null ? null : 'ending '.$account->last_four])) }}</span></th>
                            <td data-label="Whose"><span @class(['who-mark', 'shared' => $account->owner_user_id === null])>{{ $account->owner_user_id === null ? 'Shared' : $names[(string) $account->owner_user_id] }}</span></td>
                            <td data-label="Kind">{{ $account->kind->label() }}</td>
                            <td class="numeric lead-cell" data-label="Balance"><span class="amount">{{ $row['balance']->format() }}</span>@isset($row['holdings'])<span class="label-note">Cash {{ $row['cash']->format() }} · holdings {{ $row['holdings']->format() }}</span>@endisset</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="total-row"><th scope="row">Total</th><td></td><td></td><td class="numeric lead-cell" data-label="Total"><span class="amount">{{ App\Money\Money::sum($rows->pluck('balance')->all())->format() }}</span></td></tr></tfoot>
            </table>
        </div>
        @if ($hasInvestments)
            <p class="muted small">An investment account has two parts: its cash, a ledger like any account's, and its holdings, at the latest prices on or before today (one never priced at cost). Its balance here is the two together; <a href="{{ route('plan.investments') }}">Holdings</a> shows what each one holds.</p>
        @endif
    @endif
</section>
