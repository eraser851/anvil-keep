@extends('anvil-ui::layouts.app')

{{--
    A gift not in money, typed by hand (Keep 0.6, plan section D, Z13): the tax year it is for,
    its tag (one for charitable giving), the date, who received it, what was given and the
    value the person states. Keep values nothing. Changing one shows its history; it can be
    removed, and the history keeps it.
      item, tags, years, history, values

    Its receipt in the vault, if the person names one (0.6's step 7).
--}}

@section('title', $item === null ? 'Add a gift not in money' : 'A gift not in money')
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg narrow">
        @include('anvil-ui::partials.error-summary', ['title' => 'There is a problem.', 'fields' => ['year' => 'g-year', 'tag' => 'g-tag', 'amount' => 'g-amount']])

        <section class="panel stack" aria-labelledby="gf">
            <div class="panel-heading"><div><p class="eyebrow">Typed by you</p><h2 id="gf">{{ $item === null ? 'Add a gift not in money' : 'Change a gift not in money' }}</h2></div></div>
            <p>The value is the one you state. Keep doesn't value anything.</p>
            @if ($tags->isEmpty())
                <p>Make a tag for charitable giving first, on <a href="{{ route('taxes.tags') }}">Taxes › Tags</a>.</p>
            @else
                <form class="stack-lg" method="post" action="{{ $item === null ? route('taxes.gifts.store') : route('taxes.gifts.update', $item) }}" novalidate>
                    @csrf
                    @if ($item !== null)
                        @method('PUT')
                    @endif
                    <div class="form-grid">
                        <div class="field">
                            <label for="g-year">Tax year it is for</label>
                            <select id="g-year" name="year" @error('year') aria-invalid="true" aria-describedby="g-year-error" @enderror>
                                @foreach ($years as $choice)
                                    <option value="{{ $choice }}" @selected($choice === $values['year'])>{{ $choice }}</option>
                                @endforeach
                            </select>
                            @error('year')<p class="error" id="g-year-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="g-tag">Tag</label>
                            <select id="g-tag" name="tag" @error('tag') aria-invalid="true" aria-describedby="g-tag-error" @enderror>
                                @foreach ($tags as $tag)
                                    <option value="{{ $tag->id }}" @selected($tag->id === $values['tag'])>{{ $tag->name }}</option>
                                @endforeach
                            </select>
                            @error('tag')<p class="error" id="g-tag-error">{{ $message }}</p>@enderror
                        </div>
                        <x-anvil-ui::field name="date" label="Date given" type="date" :value="$values['date']" required />
                    </div>
                    <x-anvil-ui::field name="recipient" label="Recipient" :value="$values['recipient']" autocomplete="off" maxlength="255" required />
                    <x-anvil-ui::field name="description" label="What was given" :value="$values['description']" placeholder="Two bags of clothing" autocomplete="off" maxlength="2000" required />
                    <div class="form-grid">
                        <div class="field">
                            <label for="g-amount">Value you state</label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="g-amount" name="amount" type="text" inputmode="decimal" value="{{ $values['amount'] }}" placeholder="0.00" autocomplete="off" @error('amount') aria-invalid="true" aria-describedby="g-amount-error" @enderror></div>
                            @error('amount')<p class="error" id="g-amount-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <x-anvil-ui::field name="note" label="Note" :value="$values['note']" optional autocomplete="off" maxlength="2000" />
                    @include('taxes.document-pick', ['documents' => $documents, 'value' => $values['document']])
                    <div class="form-actions">
                        <button type="submit" class="button primary">{{ $item === null ? 'Add the gift' : 'Save changes' }}</button>
                        <a class="button secondary" href="{{ route('taxes.charitable', ['year' => $item?->tax_year ?? $values['year']]) }}">Cancel</a>
                    </div>
                </form>
            @endif
        </section>

        @if ($item !== null)
            <section class="panel stack" aria-labelledby="g-remove">
                <h2 id="g-remove">Remove it</h2>
                <p>It leaves the charitable giving of {{ $item->tax_year }}. The history keeps it.</p>
                <form method="post" action="{{ route('taxes.gifts.destroy', $item) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button danger">Remove this gift</button>
                </form>
            </section>
            @include('investments.history', ['history' => $history, 'what' => 'this gift'])
        @endif
    </div>
@endsection
