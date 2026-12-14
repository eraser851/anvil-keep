@extends('anvil-ui::layouts.app')

@use('App\Invest\ActivityForm')
@use('App\Invest\HoldingMethods')
@use('App\Support\Show')

{{--
    Adding or changing investment activity, step 2 (Keep 0.5, plan step 8, mockups YM10 to
    YM25, YM47 to YM49): only the fields the kind needs, and beside them the preview of
    what it makes: its cash, the lots it makes, a sale's pieces and the lots left. The
    preview is worked out by Keep itself (ActivityPreview) when "Preview" is pressed;
    nothing is saved until "Save". A sale can take its lots first in, first out or
    the lots you choose.
      kind, title, lead   the form's kind (ActivityForm::KINDS) and its words
      current             the values to show: what was typed, or the activity's own
      activity            the stored activity being changed, or null
      accounts            the investment accounts; securities  the choosable securities
      held                for a sale and the kinds that take from lots: ['held' => quantity, 'lots' => [...]] just before it
      method              the holding's lot method (App\Invest\LotMethod) or null
      choosing            the sale's lots are being chosen
      preview             ActivityPreview::run()'s result, or null
      reconciledAsk       the reconciled cash rows the change would alter, when it asks first
--}}

@php
    $editing = $activity !== null;
    $v = fn (string $key): string => is_scalar($current[$key] ?? null) ? (string) $current[$key] : '';
    $accountOptions = $accounts->mapWithKeys(fn ($a) => [$a->id => $a->name])->all();
    $securityOptions = $securities->mapWithKeys(fn ($s) => [$s->id => $s->label()])->all();
    $places = $security !== null ? 'Up to '.$security->scale.' decimal places for '.$security->symbol.'.' : null;
    $heldLine = $held !== null && $v('date') !== '' ? 'Held on '.Show::monthDay($v('date')).': '.$held['held'].'.' : $places;
    $formAction = $editing ? route('plan.investments.activity.update', $activity->id) : route('plan.investments.activity.store', $kind);
    $pageTitle = $editing ? 'Change activity' : 'Add activity';
@endphp

@section('title', ($editing ? $title.': change activity' : $title.': add activity'))
@section('heading', $pageTitle)

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Activity' => route('plan.investments.activity'), ($editing ? $title : 'Step 2 of 2') => null]" />
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')

        <div class="act-layout">
            <section class="panel" aria-labelledby="form-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">{{ $editing ? 'Saved activity' : 'Step 2 of 2' }}</p>
                        <h2 id="form-title">{{ $title }}</h2>
                        <p class="muted small">{{ $lead }} @unless ($editing)<a href="{{ route('plan.investments.activity.create', array_filter(['account' => $v('account')])) }}">Change the kind</a>@endunless</p>
                    </div>
                </div>

                <form method="post" action="{{ $formAction }}" class="stack" novalidate>
                    @csrf
                    @if ($editing)
                        @method('PUT')
                    @endif
                    {{-- Enter in a field presses the form's first submit button: this one saves (hidden; the real buttons follow). --}}
                    <div class="visually-hidden" aria-hidden="true"><button type="submit" name="action" value="save" tabindex="-1">Save</button></div>
                    @if ($kind === 'sell')
                        <input type="hidden" name="lots" value="{{ $choosing ? 'chosen' : 'fifo' }}">
                    @endif

                    @if ($reconciledAsk)
                        <div class="notice warning" role="alert">
                            <strong>Its cash is reconciled.</strong>
                            @foreach ($reconciledAsk as $r)
                                {{ $r['payee'] }}, {{ $r['amount'] }} on {{ $r['date'] }} in {{ $r['account'] }}, is on the statement of {{ $r['statement'] }}, which matched to the cent; this change {{ $r['what'] === 'removed' ? 'removes it' : 'changes it' }}.
                            @endforeach
                            That statement would no longer add up; Keep will mark it <q>Changed since</q> so you can check it.
                        </div>
                    @endif

                    <div class="form-grid">
                        @include('investments.select', ['name' => 'account', 'label' => $kind === 'transfer' ? 'From' : 'Account', 'options' => $accountOptions, 'selected' => $v('account'), 'placeholder' => 'Choose an account'])
                        <x-anvil-ui::field name="date" label="Date" type="date" :value="$v('date')" required />
                    </div>

                    @switch($kind)
                        @case('buy')
                        @case('sell')
                            @include('investments.select', ['name' => 'security', 'label' => 'Security', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a security or coin'])
                            <div class="form-grid">
                                <x-anvil-ui::field name="quantity" :label="$kind === 'buy' ? 'Quantity' : 'Quantity sold'" :value="$v('quantity')" inputmode="decimal" autocomplete="off" :help="$kind === 'sell' ? $heldLine : $places" />
                                <x-anvil-ui::field name="price" label="Price a share" :value="$v('price')" inputmode="decimal" autocomplete="off" help="Or type the total instead." />
                                <x-anvil-ui::field name="total" :label="$kind === 'buy' ? 'Total cost, before the fee' : 'Proceeds, before the fee'" :value="$v('total')" inputmode="decimal" autocomplete="off" help="Left empty, it is the quantity times the price, to the cent." />
                                <x-anvil-ui::field name="fee" label="Fee" :value="$v('fee')" inputmode="decimal" autocomplete="off" :optional="true" :help="$kind === 'buy' ? 'Added to the lot\'s basis.' : 'Taken from the proceeds.'" />
                            </div>
                            @if ($kind === 'sell')
                                @if ($choosing)
                                    <fieldset class="stack" aria-describedby="pick-total{{ $errors->has('picks') ? ' field-picks-error' : '' }}">
                                        <legend>Sell from these lots</legend>
                                        <div class="table-wrap" role="region" aria-labelledby="pick-cap" tabindex="0">
                                            <table class="lot-table lot-pick two-line">
                                                <caption id="pick-cap" class="visually-hidden">The open lots on the sale's date, oldest first</caption>
                                                <thead><tr><th scope="col">Acquired</th><th scope="col" class="numeric">Open</th><th scope="col" class="numeric">Basis</th><th scope="col" class="numeric">Sell from it</th></tr></thead>
                                                <tbody>
                                                    @forelse ($held['lots'] as $lot)
                                                        <tr>
                                                            <th scope="row"><time datetime="{{ $lot['acquired'] }}">{{ Show::shortDay($lot['acquired']) }}</time><span class="label-note">{{ $lot['term'] }} term on {{ Show::monthDay($v('date')) }}</span></th>
                                                            <td class="numeric" data-label="Open">{{ Show::quantity($lot['quantity']) }}</td>
                                                            <td class="numeric" data-label="Basis">@if ($lot['basis'] !== null)<span class="amount">{{ $lot['basis'] }}</span>@else<span class="muted">Unknown</span>@endif</td>
                                                            <td class="numeric lead-cell" data-label="Sell from it"><label class="visually-hidden" for="pick-{{ $lot['origin'] }}">Sell from the lot acquired {{ Show::shortDay($lot['acquired']) }}</label><input id="pick-{{ $lot['origin'] }}" name="pick[{{ $lot['origin'] }}]" type="text" inputmode="decimal" autocomplete="off" value="{{ is_array($current['pick'] ?? null) ? ($current['pick'][$lot['origin']] ?? '') : '' }}" data-pick-lot></td>
                                                        </tr>
                                                    @empty
                                                        <tr><td colspan="4" class="muted">No open lots in this account on that day.</td></tr>
                                                    @endforelse
                                                </tbody>
                                            </table>
                                        </div>
                                        <p id="pick-total" class="running-total" role="status" aria-live="polite" data-pick-total data-pick-of="{{ $v('quantity') }}" data-pick-scale="{{ $security?->scale }}">Type what you sell from each lot; together they make the quantity sold.</p>
                                        @error('picks')
                                            <p class="error" id="field-picks-error">{{ $message }}</p>
                                        @enderror
                                    </fieldset>
                                    <p class="kind-line"><span>Lots used: <strong>the lots you choose</strong></span><button type="submit" class="button secondary small" name="action" value="fifo">Use the holding's method instead</button></p>
                                @else
                                    <p class="kind-line"><span>Lots used: <strong>{{ HoldingMethods::words($method ?? App\Invest\LotMethod::Fifo) }}</strong> (the holding's method)</span>@if (($method ?? null) !== App\Invest\LotMethod::Average)<button type="submit" class="button secondary small" name="action" value="choose">Choose the lots instead</button>@endif</p>
                                    @if ($held === null)
                                        <p class="help">Choose the account, the security and the date first: the lots are those open on that day.</p>
                                    @endif
                                @endif
                            @endif
                            @break

                        @case('dividend')
                            @include('investments.select', ['name' => 'security', 'label' => 'Security', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a security or coin'])
                            <x-anvil-ui::field name="amount" label="Amount" :value="$v('amount')" inputmode="decimal" autocomplete="off" help="Paid in cash. One that bought more shares is a reinvested dividend: change the kind." />
                            @break

                        @case('reinvested_dividend')
                            @include('investments.select', ['name' => 'security', 'label' => 'Security', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a security or coin'])
                            <div class="form-grid">
                                <x-anvil-ui::field name="amount" label="Dividend amount" :value="$v('amount')" inputmode="decimal" autocomplete="off" help="It is income, and the new lot's basis." />
                                <x-anvil-ui::field name="quantity" label="Shares it bought" :value="$v('quantity')" inputmode="decimal" autocomplete="off" :help="$places" />
                            </div>
                            @break

                        @case('interest')
                            <x-anvil-ui::field name="amount" label="Amount" :value="$v('amount')" inputmode="decimal" autocomplete="off" />
                            @break

                        @case('fee')
                            <div class="form-grid">
                                <x-anvil-ui::field name="amount" label="Amount" :value="$v('amount')" inputmode="decimal" autocomplete="off" />
                                <div class="field">
                                    <label for="field-category">Category</label>
                                    <select id="field-category" name="category" @if ($errors->has('category')) aria-invalid="true" aria-describedby="field-category-error" @endif>
                                        <option value="">Needs a category</option>
                                        @include('partials.category-options', ['categories' => $categories, 'selected' => $v('category'), 'current' => null])
                                    </select>
                                    @error('category')
                                        <p class="error" id="field-category-error">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>
                            @include('investments.select', ['name' => 'security', 'label' => 'Security', 'optional' => true, 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'None', 'help' => 'Only if the fee belongs to one holding. It never changes a lot.'])
                            @break

                        @case('split')
                            @include('investments.select', ['name' => 'security', 'label' => 'Security', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a security or coin'])
                            <fieldset class="stack">
                                <legend>Ratio, new shares for old</legend>
                                <div class="form-grid">
                                    <x-anvil-ui::field name="ratio_new" label="New" :value="$v('ratio_new')" inputmode="numeric" autocomplete="off" />
                                    <x-anvil-ui::field name="ratio_old" label="Old" :value="$v('ratio_old')" inputmode="numeric" autocomplete="off" />
                                </div>
                                <p class="help">4 new for 1 old is a 4:1 split; 1 new for 10 old is a reverse split.</p>
                            </fieldset>
                            @break

                        @case('cash_in_lieu')
                            @include('investments.select', ['name' => 'security', 'label' => 'Security', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a security or coin'])
                            <div class="form-grid">
                                <x-anvil-ui::field name="quantity" label="Fraction of a share" :value="$v('quantity')" inputmode="decimal" autocomplete="off" :help="$heldLine" />
                                <x-anvil-ui::field name="amount" label="Cash received" :value="$v('amount')" inputmode="decimal" autocomplete="off" />
                            </div>
                            @break

                        @case('symbol_change')
                            @include('investments.select', ['name' => 'security', 'label' => 'Security', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a security or coin', 'help' => 'Its symbol before the change. Earlier activity keeps showing the symbol it had on its date.'])
                            <div class="form-grid">
                                <x-anvil-ui::field name="new_symbol" label="New symbol" :value="$v('new_symbol')" autocomplete="off" maxlength="20" />
                                <x-anvil-ui::field name="new_name" label="New name" :optional="true" :value="$v('new_name')" autocomplete="off" maxlength="100" help="Leave it empty if only the symbol changed." />
                            </div>
                            @break

                        @case('transfer')
                            @include('investments.select', ['name' => 'security', 'label' => 'Coin or security', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a security or coin'])
                            <div class="form-grid">
                                @include('investments.select', ['name' => 'to', 'label' => 'To', 'options' => $accountOptions, 'selected' => $v('to'), 'placeholder' => 'Choose an account'])
                                <x-anvil-ui::field name="quantity" label="Quantity sent, with the fee" :value="$v('quantity')" inputmode="decimal" autocomplete="off" :help="$heldLine" />
                            </div>
                            <fieldset class="stack">
                                <legend>Network fee, paid in the coin <span class="muted">(optional)</span></legend>
                                <div class="form-grid">
                                    <x-anvil-ui::field name="fee_quantity" label="Fee quantity" :value="$v('fee_quantity')" inputmode="decimal" autocomplete="off" help="What arrives is the quantity sent less this." />
                                    <x-anvil-ui::field name="fee_value" label="Fee's dollar value" :value="$v('fee_value')" inputmode="decimal" autocomplete="off" help="Its value when sent. The fee is a small sale at that value." />
                                </div>
                            </fieldset>
                            @break

                        @case('received')
                            @include('investments.select', ['name' => 'security', 'label' => 'Coin', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a coin'])
                            <div class="form-grid">
                                <x-anvil-ui::field name="quantity" label="Quantity received" :value="$v('quantity')" inputmode="decimal" autocomplete="off" :help="$places" />
                                <x-anvil-ui::field name="value" label="Value when received" :value="$v('value')" inputmode="decimal" autocomplete="off" help="In dollars, on the day it came under your control." />
                            </div>
                            @include('investments.select', ['name' => 'what', 'label' => 'What it was', 'optional' => true, 'options' => array_combine(ActivityForm::RECEIVED_WHAT, ActivityForm::RECEIVED_WHAT), 'selected' => $v('what'), 'placeholder' => 'Choose', 'help' => 'Kept as the memo when the memo is empty.'])
                            @break

                        @case('trade')
                            <div class="form-grid">
                                @include('investments.select', ['name' => 'security', 'label' => 'Coin given', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a coin'])
                                <x-anvil-ui::field name="quantity" label="Quantity given" :value="$v('quantity')" inputmode="decimal" autocomplete="off" :help="$heldLine" />
                                @include('investments.select', ['name' => 'got', 'label' => 'Coin got', 'options' => $securityOptions, 'selected' => $v('got'), 'placeholder' => 'Choose a coin'])
                                <x-anvil-ui::field name="got_quantity" label="Quantity got" :value="$v('got_quantity')" inputmode="decimal" autocomplete="off" />
                            </div>
                            <x-anvil-ui::field name="value" label="Dollar value of the trade" :value="$v('value')" inputmode="decimal" autocomplete="off" help="What the coins were worth at the time. It is the sale's proceeds and the new lot's basis." />
                            <x-anvil-ui::field name="fee" label="Fee paid in dollars" :optional="true" :value="$v('fee')" inputmode="decimal" autocomplete="off" help="Taken from the account's cash and from the sale's proceeds." />
                            @break

                        @case('opening')
                            @include('investments.select', ['name' => 'security', 'label' => 'Security', 'options' => $securityOptions, 'selected' => $v('security'), 'placeholder' => 'Choose a security or coin'])
                            <div class="form-grid">
                                <x-anvil-ui::field name="quantity" label="Quantity" :value="$v('quantity')" inputmode="decimal" autocomplete="off" :help="$places" />
                                <x-anvil-ui::field name="acquired_on" label="Acquired on" type="date" :value="$v('acquired_on')" help="For the term. If you bought at different times, add one opening position for each." />
                                <x-anvil-ui::field name="basis" label="Basis" :value="$v('basis')" inputmode="decimal" autocomplete="off" help="What it cost, with fees." />
                            </div>
                            <div class="check-line">
                                <label class="choice"><input type="checkbox" name="basis_unknown" value="1" @checked($v('basis_unknown') === '1')><span>I don't know the basis</span></label>
                                <span class="help">Its sales show <q>basis missing</q> until you add it.</span>
                            </div>
                            @break
                    @endswitch

                    <x-anvil-ui::field name="memo" label="Memo" :optional="true" :value="$v('memo')" autocomplete="off" maxlength="255" />

                    <div class="form-actions">
                        @if ($reconciledAsk)
                            <button type="submit" class="button primary" name="action" value="save" formnovalidate>Change it anyway</button>
                            <input type="hidden" name="reconciled_ok" value="1">
                            <a class="button secondary" href="{{ $editing ? route('plan.investments.activity.edit', $activity->id) : route('plan.investments.activity') }}">Keep it as reconciled</a>
                        @else
                            <button type="submit" class="button primary" name="action" value="save">Save</button>
                            <button type="submit" class="button secondary" name="action" value="preview">Preview</button>
                            <a href="{{ route('plan.investments.activity') }}">Cancel</a>
                        @endif
                        @if ($editing)
                            <a class="button danger" href="{{ route('plan.investments.activity.delete', $activity->id) }}">Remove…</a>
                        @endif
                    </div>
                </form>
            </section>

            <section class="panel preview-panel" aria-labelledby="prev-title">
                <div class="panel-heading"><div><p class="eyebrow">Preview, nothing saved yet</p><h2 id="prev-title">What this makes</h2></div></div>
                @if ($preview === null)
                    <p class="muted">Press <strong>Preview</strong> to see the cash, the lots and any sale pieces this makes before you save it. Keep works them out as saving would, and keeps nothing.</p>
                @elseif ($preview['error'] !== null)
                    <p>Saving it would be refused: {{ $preview['error'] }}</p>
                @else
                    @include('investments.activity.preview', ['preview' => $preview])
                @endif
            </section>
        </div>

        @include('investments.history', ['history' => $history, 'what' => 'this activity'])
    </div>
    @include('partials.advice-foot')
@endsection
