@extends('anvil-ui::layouts.app')

{{--
    Spending › Rules (Keep 0.2, plan decision V6; mockup question VM13): the rules in the
    order they run, numbered, each with what it looks for, what it sets and how many
    transactions it set in the last 12 months; a rule that is turned off keeps its place.
    Each row has Edit and Turn off. "Change the order" (?order=1, so it needs no script and
    a reload keeps it) shows Up and Down in their place (no drag), and "Done" goes back.
--}}

@use('App\Rules\RuleText')
@use('App\Support\Show')

@section('title', 'Rules')
@section('eyebrow', 'Spending')
@section('heading', 'Rules')

@php
    $canOrder = $rules->count() > 1 && Gate::allows('change-household');
    $ordering = $canOrder && request()->boolean('order');
@endphp

@section('actions')
    @if ($ordering)
    <a class="button primary" href="{{ route('rules.index') }}">Done</a>
    @else
    @if ($canOrder)
        <a class="button secondary" href="{{ route('rules.index', ['order' => 1]) }}">Change the order</a>
    @endif
    @if ($rules->isNotEmpty())
        <x-change-link class="button secondary" href="{{ route('rules.apply') }}">Apply to past</x-change-link>
    @endif
    <x-change-link class="button primary" href="{{ route('rules.create') }}">Add a rule</x-change-link>
    @endif
@endsection

@section('content')
    @include('partials.spending-tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($rules->isEmpty())
            <x-empty-state illustration="rules" title="No rules yet">
                When you rename a payee or choose a category by hand, Keep offers to do the same for the rest. Nothing becomes a rule until you say so.
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('rules.create') }}">Add a rule</x-change-link>
                </x-slot:actions>
            </x-empty-state>
        @else
            <p class="lead">Rules run in this order on every import. For each change (the payee, the category, a transfer), the first rule that makes it wins. A rule never changes what you set yourself.</p>

            <section class="panel" aria-labelledby="rules-title">
                <div class="panel-heading"><div><h2 id="rules-title">Your rules</h2></div></div>
                <ol class="rule-list">
                    @foreach ($rules as $rule)
                        <li @class(['off' => ! $rule->enabled])>
                            <span class="rule-number">{{ $rule->position }}</span>
                            <div class="rule-body">
                                <p class="rule-name">{{ $rule->name }}</p>
                                <p>{{ RuleText::sentence($rule) }}</p>
                                <p class="muted small">@if ($rule->enabled) Set {{ Show::count($counts[$rule->id] ?? 0, 'transaction') }} in the last 12 months. @if (($counts[$rule->id] ?? 0) > 0)<a href="{{ route('spending', ['rule' => $rule->id, 'month' => 'all']) }}">See them</a>@endif @else Off: it sets nothing until you turn it on. @endif</p>
                            </div>
                            <div class="row-actions">
                                @if ($ordering)
                                @unless ($loop->first)
                                    <form method="post" action="{{ route('rules.move', $rule) }}">@csrf<input type="hidden" name="order" value="1"><input type="hidden" name="direction" value="up"><button type="submit" class="button secondary small">Up<span class="visually-hidden">: move {{ $rule->name }} up</span></button></form>
                                @endunless
                                @unless ($loop->last)
                                    <form method="post" action="{{ route('rules.move', $rule) }}">@csrf<input type="hidden" name="order" value="1"><input type="hidden" name="direction" value="down"><button type="submit" class="button secondary small">Down<span class="visually-hidden">: move {{ $rule->name }} down</span></button></form>
                                @endunless
                                @else
                                <x-change-link class="button secondary small" href="{{ route('rules.edit', $rule) }}">Edit<span class="visually-hidden"> {{ $rule->name }}</span></x-change-link>
                                @can('change-household')
                                <form method="post" action="{{ route('rules.toggle', $rule) }}">@csrf<button type="submit" class="button secondary small">{{ $rule->enabled ? 'Turn off' : 'Turn on' }}<span class="visually-hidden"> {{ $rule->name }}</span></button></form>
                                @endcan
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif
    </div>
@endsection
