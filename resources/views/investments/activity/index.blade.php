@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

{{--
    Plan › Investments › Activity (Keep 0.5, plan step 8, mockup YM46): every investment
    activity, oldest first, filtered by account, security or kind. Each row shows the symbol
    the security had on its date.
--}}

@section('title', 'Activity')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@section('actions')
    <x-change-link class="button primary" href="{{ route('plan.investments.activity.create', array_filter(['account' => $filters['account']])) }}">Add activity</x-change-link>
    <x-change-link class="button secondary" href="{{ route('plan.investments.activity.import', array_filter(['account' => $filters['account']])) }}">Import activity</x-change-link>
    <a class="button secondary" href="{{ route('plan.investments.activity.imports', array_filter(['account' => $filters['account']])) }}">Past imports</a>
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')

        @if ($accounts->isEmpty())
            <x-empty-state illustration="accounts" title="No investment accounts yet" viewer="Investment activity goes in a brokerage, retirement, crypto exchange or crypto wallet account. There is none yet.">
                Investment activity goes in a brokerage, retirement, crypto exchange or crypto wallet account. Add one, or change an account's kind on its edit page (an HSA, for one, is a retirement account).
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('accounts.create') }}">Add an account</x-change-link>
                </x-slot:actions>
            </x-empty-state>
        @else
            <form class="controls" method="get" action="{{ route('plan.investments.activity') }}">
                <div class="field">
                    <label for="ac-account">Account</label>
                    <select id="ac-account" name="account">
                        <option value="">All investment accounts</option>
                        @foreach ($accounts as $a)
                            <option value="{{ $a->id }}" @selected($filters['account'] === $a->id)>{{ $a->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="ac-sec">Security</label>
                    <select id="ac-sec" name="security">
                        <option value="">All</option>
                        @foreach ($securities as $s)
                            <option value="{{ $s->id }}" @selected($filters['security'] === $s->id)>{{ $s->symbol }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="ac-show">Kind</label>
                    <select id="ac-show" name="show">
                        <option value="">Every kind</option>
                        @foreach (App\Invest\ActivityForm::KINDS as $k)
                            <option value="{{ $k }}" @selected($filters['show'] === $k)>{{ App\Invest\ActivityForm::title($k) }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="button secondary">Show</button>
            </form>

            <section class="panel" aria-labelledby="act-title">
                <div class="panel-heading">
                    <div>
                        @if ($filters['account'] !== null)
                            <p class="eyebrow">{{ $accounts->firstWhere('id', $filters['account'])?->name }}</p>
                        @endif
                        <h2 id="act-title">Activity</h2>
                        <p class="muted small">The cash of a buy, a sale, a reinvestment or a cash in lieu is an investment leg: it is left out of Spending, the budget and Home's money in and out, as transfers are. Dividends and interest count as income; a stand-alone fee counts as spending. Each row shows the symbol on its date.</p>
                    </div>
                </div>

                @if ($rows === [])
                    <p class="muted">{{ $total === 0 && array_filter($filters) === [] ? 'No investment activity yet. Add the first: an opening position for what you held before you started, or a buy.' : 'No activity matches.' }}</p>
                @else
                    <div class="table-wrap" role="region" aria-labelledby="act-cap" tabindex="0">
                        <table class="act-table two-line">
                            <caption id="act-cap" class="visually-hidden">Investment activity, oldest first</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col">Kind</th>
                                    @if ($filters['account'] === null)<th scope="col">Account</th>@endif
                                    <th scope="col">Security</th>
                                    <th scope="col" class="numeric">Quantity</th>
                                    <th scope="col" class="numeric">Cash</th>
                                    <th scope="col">What it does to the lots</th>
                                    <th scope="col"><span class="visually-hidden">Change</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr>
                                        <th scope="row"><time datetime="{{ $row['date'] }}">{{ Show::shortDay($row['date']) }}</time></th>
                                        <td data-label="Kind">{{ $row['label'] }}</td>
                                        @if ($filters['account'] === null)<td data-label="Account">{{ $row['account'] }}</td>@endif
                                        <td data-label="Security">@if ($row['symbol'] !== null)<span class="sym">{{ $row['symbol'] }}</span>@else<span class="muted">—</span>@endif</td>
                                        <td class="numeric" data-label="Quantity">{{ Show::quantity($row['quantity']) }}</td>
                                        <td class="numeric lead-cell" data-label="Cash">@forelse ($row['cash'] as $amount)<span class="amount">{{ $amount->formatSigned() }}</span>@if (! $loop->last)<br>@endif @empty<span class="muted">No cash</span>@endforelse</td>
                                        <td class="wide-cell" data-label="Lots">{{ $row['lots'] }}</td>
                                        <td data-label="">
                                            <x-change-link href="{{ route('plan.investments.activity.edit', $row['edit_id']) }}">Change<span class="visually-hidden"> the {{ mb_strtolower($row['label']) }} of {{ Show::shortDay($row['date']) }}</span></x-change-link>
                                            @if ($row['sell'])
                                                · <x-change-link href="{{ route('plan.investments.activity.lots', $row['id']) }}">Lots<span class="visually-hidden"> of the sale of {{ Show::shortDay($row['date']) }}</span></x-change-link>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @include('partials.pager', ['total' => $total, 'page' => $page, 'perPage' => App\Http\Controllers\InvestmentActivityController::PER_PAGE, 'what' => $total === 1 ? ' activity' : ' activities'])
                @endif
            </section>
        @endif
    </div>
    @include('partials.advice-foot')
@endsection
