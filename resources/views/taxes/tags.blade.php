@extends('anvil-ui::layouts.app')

{{--
    Taxes › Tags (Keep 0.6, plan section A; mockups tags, tags-empty, tags-name-used): the
    list in the order it shows everywhere, each tag's items and total in the year, how they
    were tagged; Edit; Retire (a used tag is retired, never deleted, as a category) or Delete
    (never used). "Change the order" (?order=1, as on Spending › Rules) shows Up and Down in
    their place, and "Done" goes back. The starter list is offered once, none ticked (Z3).
    Then the categories that suggest a tag and the rules that add one (Z4), and "Make your own".
--}}

@use('App\Support\Show')

@section('title', 'Tax tags')
@section('eyebrow', 'Taxes')
@section('heading', 'Tax tags')

@php
    $canOrder = $tags->count() > 1 && Gate::allows('change-household');
    $ordering = $canOrder && request()->boolean('order');
    $inYear = request()->has('year') ? ['year' => $year] : [];
@endphp

@if ($canOrder)
    @section('actions')
        @if ($ordering)
            <a class="button primary" href="{{ route('taxes.tags', $inYear) }}">Done</a>
        @else
            <a class="button secondary" href="{{ route('taxes.tags', $inYear + ['order' => 1]) }}">Change the order</a>
        @endif
    @endsection
@endif

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($tags->isEmpty())
            <x-empty-state illustration="rules" title="No tags yet" viewer="A tag is a label beside the category for what someone may want at tax time.">
                A tag is a label beside the category for what you may want at tax time. Choose some from the list below, or make your own.
            </x-empty-state>
            @can('change-household')
                @include('taxes.starters', ['names' => $starters, 'offered' => $offerStarters])
            @endcan
        @else
            <p class="lead">Your tags, in the order they are listed everywhere. A tag that has been used can be retired, never deleted, as a category.</p>
            <p class="muted" data-sign-rule>Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total.</p>

            <section class="panel" aria-labelledby="tags-title">
                <div class="panel-heading"><div><h2 id="tags-title">Your tags</h2><p class="muted small">A tag counts each item's whole amount. To tag part of a purchase, split it first.</p></div></div>
                <div class="table-wrap">
                    <table class="stack-table">
                        <caption class="visually-hidden">Your tags, with their items and totals in {{ $year }}</caption>
                        <thead><tr><th scope="col">Tag</th><th scope="col">Purpose</th><th scope="col" class="numeric">Items in {{ $year }}</th><th scope="col" class="numeric">Total in {{ $year }}</th><th scope="col">How they were tagged</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
                        <tbody>
                            @foreach ($tags as $tag)
                                @php
                                    $row = $byTag->get($tag->id);
                                    $how = array_values(array_filter([
                                        ($row['by']['rule'] ?? 0) > 0 ? $row['by']['rule'].' by rule' : null,
                                        ($row['by']['category'] ?? 0) > 0 ? $row['by']['category'].' by category' : null,
                                        ($row['by']['you'] ?? 0) > 0 ? $row['by']['you'].' by you' : null,
                                    ]));
                                @endphp
                                <tr>
                                    <td data-label="Tag"><strong>{{ $tag->name }}</strong>@if ($tag->note !== null)<span class="meta">{{ $tag->note }}</span>@endif @if ($tag->isRetired())<span class="meta">Retired: it stays on its items and in their totals.</span>@endif</td>
                                    <td data-label="Purpose">{{ $tag->purpose->label() }}</td>
                                    <td data-label="Items in {{ $year }}" class="numeric">{{ number_format($row['count'] ?? 0) }}</td>
                                    <td data-label="Total in {{ $year }}" class="numeric main-amount"><a class="amount" href="{{ route('taxes.tags.show', [$tag, 'year' => $year]) }}">{{ ($row['total'] ?? App\Money\Money::zero())->format() }}<span class="visually-hidden">: the items tagged {{ $tag->name }} in {{ $year }}</span></a></td>
                                    <td data-label="How they were tagged">{{ $how === [] ? 'Not used in '.$year : implode(', ', $how) }}</td>
                                    <td class="actions-cell">
                                        <div class="row-actions one-line">
                                            @if ($ordering)
                                            @unless ($loop->first)
                                                <form method="post" action="{{ route('taxes.tags.move', $tag) }}">@csrf<input type="hidden" name="order" value="1">@if (request()->has('year'))<input type="hidden" name="year" value="{{ $year }}">@endif<input type="hidden" name="direction" value="up"><button type="submit" class="button secondary small">Up<span class="visually-hidden">: move {{ $tag->name }} up</span></button></form>
                                            @endunless
                                            @unless ($loop->last)
                                                <form method="post" action="{{ route('taxes.tags.move', $tag) }}">@csrf<input type="hidden" name="order" value="1">@if (request()->has('year'))<input type="hidden" name="year" value="{{ $year }}">@endif<input type="hidden" name="direction" value="down"><button type="submit" class="button secondary small">Down<span class="visually-hidden">: move {{ $tag->name }} down</span></button></form>
                                            @endunless
                                            @else
                                            <x-change-link class="button secondary small" href="{{ route('taxes.tags.edit', $tag) }}">Edit<span class="visually-hidden"> {{ $tag->name }}</span></x-change-link>
                                            @if ($tag->isRetired())
                                                @can('change-household')
                                                <form method="post" action="{{ route('taxes.tags.restore', $tag) }}">@csrf<button type="submit" class="button secondary small">Bring back<span class="visually-hidden"> {{ $tag->name }}</span></button></form>
                                                @endcan
                                            @elseif ($used[$tag->id])
                                                @can('change-household')
                                                <form method="post" action="{{ route('taxes.tags.retire', $tag) }}">@csrf<button type="submit" class="button secondary small">Retire<span class="visually-hidden"> {{ $tag->name }}</span></button></form>
                                                @endcan
                                            @else
                                                @can('change-household')
                                                <form method="post" action="{{ route('taxes.tags.destroy', $tag) }}">@csrf @method('DELETE')<button type="submit" class="button danger small">Delete<span class="visually-hidden"> {{ $tag->name }}</span></button></form>
                                                @endcan
                                            @endif
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel stack" aria-labelledby="auto-title">
                <h2 id="auto-title">Tags added for you</h2>
                <h3>Categories that suggest a tag</h3>
                @forelse ($suggesting as $category)
                    @if ($loop->first)<ul class="stack-sm">@endif
                    <li><x-change-link :text="true" href="{{ route('categories.tag', $category) }}">{{ $category->label() }}</x-change-link> suggests {{ $category->suggestedTag->name }}</li>
                    @if ($loop->last)</ul>@endif
                @empty
                    <p class="muted">None yet. A category suggests a tag from <q>Suggested tax tag</q> under its Rename, on <a href="{{ route('categories.index') }}">Spending › Categories</a>.</p>
                @endforelse
                <h3>Rules that add a tag</h3>
                @forelse ($rules as $rule)
                    @if ($loop->first)<ul class="stack-sm">@endif
                    <li><x-change-link :text="true" href="{{ route('rules.edit', $rule) }}">Rule {{ $rule->position }}, “{{ $rule->name }}”</x-change-link> adds {{ $rule->tag?->name }} ({{ Show::count($ruleCounts[$rule->id] ?? 0, 'item') }} in {{ $year }}){{ $rule->enabled ? '' : ', but it is off' }}</li>
                    @if ($loop->last)</ul>@endif
                @empty
                    <p class="muted">None yet. A rule's <q>Add a tag</q> is on <a href="{{ route('rules.index') }}">Spending › Rules</a>.</p>
                @endforelse
                <p>Your own choices win: a tag you remove from an item is never added to it again by a rule or a category.</p>
            </section>

            @if ($starters !== [])
                @can('change-household')
                <details class="disclosure">
                    <summary>More from the starter list ({{ count($starters) }})</summary>
                    @include('taxes.starters', ['names' => $starters, 'offered' => false])
                </details>
                @endcan
            @endif
        @endif

        @can('change-household')
        <section class="panel stack" aria-labelledby="make-title">
            <h2 id="make-title">Make your own</h2>
            <form class="stack" method="post" action="{{ route('taxes.tags.store') }}" novalidate>
                @csrf
                @include('taxes.tag-fields', ['values' => $values, 'purposes' => $purposes, 'prefix' => 'tg'])
                <div class="form-actions"><button type="submit" class="button primary">Add the tag</button></div>
            </form>
        </section>
        @endcan
    </div>
@endsection
