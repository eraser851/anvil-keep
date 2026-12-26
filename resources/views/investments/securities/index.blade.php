@extends('anvil-ui::layouts.app')

{{--
    Plan › Investments › Securities (Keep 0.5, plan section B, step 8; no mockup draws this
    page): the stocks, funds, bonds and coins the activity names, by symbol.
      securities  every security; counts [security id => activities]; renamed  ids with a symbol change
--}}

@section('title', 'Securities')
@section('eyebrow', 'Plan')
@section('heading', 'Securities')

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')

        <section class="panel" aria-labelledby="sec-title">
            <div class="panel-heading">
                <div>
                    <h2 id="sec-title">Your securities</h2>
                    <p class="muted small">Each stock, fund, bond or coin once, whichever accounts hold it. A symbol is kept in capitals; the decimal places are how exact its quantities are.</p>
                </div>
                <x-change-link class="button primary" href="{{ route('plan.investments.securities.create') }}">Add a security</x-change-link>
            </div>

            @if ($securities->isEmpty())
                <p class="muted">No securities yet. Add the ones your accounts hold, then their activity.</p>
            @else
                <div class="table-wrap" role="region" aria-labelledby="sec-cap" tabindex="0">
                    <table class="sec-table two-line">
                        <caption id="sec-cap" class="visually-hidden">Securities, by symbol</caption>
                        <thead><tr><th scope="col">Symbol and name</th><th scope="col">Type</th><th scope="col" class="numeric">Decimal places</th><th scope="col" class="numeric">Activities</th><th scope="col"><span class="visually-hidden">Change</span></th></tr></thead>
                        <tbody>
                            @foreach ($securities as $s)
                                <tr>
                                    <th scope="row"><span class="sym">{{ $s->symbol }}</span><span class="sec-name">{{ $s->name }}@if (in_array($s->id, $renamed, true)), renamed by a symbol change @endif{{ '' }}@if ($s->retired_at !== null), retired @endif</span></th>
                                    <td data-label="Type">{{ $s->type->label() }}</td>
                                    <td class="numeric" data-label="Decimal places">{{ $s->scale }}</td>
                                    <td class="numeric lead-cell show-label" data-label="Activities">{{ number_format((int) ($counts[$s->id] ?? 0)) }}</td>
                                    <td data-label=""><x-change-link href="{{ route('plan.investments.securities.edit', $s) }}">Edit<span class="visually-hidden"> {{ $s->symbol }}</span></x-change-link></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
    @include('partials.advice-foot')
@endsection
