@extends('anvil-ui::layouts.app')

{{--
    Adding or editing a security (Keep 0.5, plan section B, step 8; no mockup draws it). Once a
    symbol change names it, its symbol and name come from its symbol changes and are shown,
    not typed. Its decimal places can be raised at any time, lowered only before it has activity.
      security  the security, or null; types  SecurityType::cases(); renamed  named by a symbol change
      used      how many activities name it; history  Describe::entries()
--}}

@php
    $editing = $security !== null;
    $title = $editing ? 'Edit '.$security->symbol : 'Add a security';
    $scaleHelp = $editing && $used > 0
        ? 'It has activity: the places can be raised (each quantity is written again, the same number) but not lowered.'
        : 'Shares usually 6, a coin 8 (Ether 18). Left empty, the type\'s usual places.';
@endphp

@section('title', $title)
@section('heading', $title)

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Securities' => route('plan.investments.securities'), ($editing ? $security->symbol : 'Add') => null]" />
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')
        <div class="page-grid">
            <section class="panel" aria-label="{{ $editing ? 'The security' : 'The new security' }}">
                <form class="stack-lg" method="post" action="{{ $editing ? route('plan.investments.securities.update', $security) : route('plan.investments.securities.store') }}" novalidate>
                    @csrf
                    @if ($editing)
                        @method('PUT')
                    @endif

                    @if ($renamed)
                        <dl class="facts">
                            <dt>Symbol</dt><dd><span class="sym">{{ $security->symbol }}</span></dd>
                            <dt>Name</dt><dd>{{ $security->name }}</dd>
                        </dl>
                        <p class="help">A symbol change in its activity gives it this symbol and name. To change them, change that activity or add another symbol change.</p>
                        <input type="hidden" name="symbol" value="{{ $security->symbol }}">
                        <input type="hidden" name="name" value="{{ $security->name }}">
                    @else
                        <div class="form-grid">
                            <x-anvil-ui::field name="symbol" label="Symbol" :value="old('symbol', $security?->symbol ?? '')" autocomplete="off" maxlength="20" help="As your broker or exchange shows it, such as VTI, BRK.B or BTC." required />
                            <x-anvil-ui::field name="name" label="Name" :value="old('name', $security?->name ?? '')" autocomplete="off" maxlength="100" required />
                        </div>
                    @endif

                    <div class="form-grid">
                        @include('investments.select', ['name' => 'type', 'label' => 'Type', 'options' => collect($types)->mapWithKeys(fn ($t) => [$t->value => $t->label()])->all(), 'selected' => old('type', $security?->type->value ?? 'stock'), 'help' => 'Average cost is offered for funds and exchange-traded funds only.'])
                        <x-anvil-ui::field name="scale" label="Decimal places" :value="old('scale', $security?->scale ?? '')" inputmode="numeric" autocomplete="off" :help="$scaleHelp" />
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="button primary">{{ $editing ? 'Save changes' : 'Add security' }}</button>
                        <a class="button secondary" href="{{ route('plan.investments.securities') }}">Cancel</a>
                        @if ($editing)
                            <a class="button danger" href="{{ route('plan.investments.securities.delete', $security) }}">Delete…</a>
                        @endif
                    </div>
                </form>
            </section>
            <aside class="panel stack" aria-labelledby="sec-help-title">
                <h2 id="sec-help-title">One security, many accounts</h2>
                <p>A security is listed once. Two accounts that hold it share it: each keeps its own lots.</p>
                <p>A new symbol for the same holding (a rename, a merger that kept the shares) is a <a href="{{ route('plan.investments.activity.form', 'symbol_change') }}">symbol change</a> in the activity, not a new security: earlier activity keeps showing the symbol it had on its date.</p>
            </aside>
        </div>
        @if ($editing)
            {{-- Keep 0.5, step 11 (deferred from step 8): retire or bring back. A retired security is left out of the pickers; its activity, lots, prices and history stay. --}}
            <section class="panel" aria-labelledby="sec-retire-title">
                <h2 id="sec-retire-title">{{ $security->retired_at === null ? 'Retire it' : 'Retired' }}</h2>
                @if ($security->retired_at === null)
                    <p>Retiring a security leaves it out of the activity form and of a price typed by hand. Its activity, lots, prices and history stay, and Holdings and Gains still show it where it is held or was sold.</p>
                    <form method="post" action="{{ route('plan.investments.securities.retire', $security) }}">
                        @csrf
                        <button type="submit" class="button secondary">Retire {{ $security->symbol }}</button>
                    </form>
                @else
                    <p>{{ $security->symbol }} was retired on {{ \App\Support\Show::shortDay($security->retired_at->format('Y-m-d')) }}: it isn't offered on the activity form or for a price typed by hand. Its activity, lots, prices and history are kept.</p>
                    <form method="post" action="{{ route('plan.investments.securities.unretire', $security) }}">
                        @csrf
                        <button type="submit" class="button secondary">Bring {{ $security->symbol }} back</button>
                    </form>
                @endif
            </section>
            @include('investments.history', ['history' => $history, 'what' => 'this security'])
        @endif
    </div>
    @include('partials.advice-foot')
@endsection
