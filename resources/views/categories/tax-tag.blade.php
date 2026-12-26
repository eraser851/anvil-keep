@extends('anvil-ui::layouts.app')

{{--
    A category's suggested tax tag (Keep 0.6, plan section A, Z4; mockup category-tag): the
    one tag new transactions in it take when saved or imported, marked "by category", and
    the preview that tags past ones, from a day or all of them. Nothing changes until the
    button is pressed; a transaction the person took the tag off is left out.
--}}

@use('App\Support\Show')

@section('title', 'Suggested tax tag: '.$category->label())
@section('heading', $category->label())

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Categories' => route('categories.index'), $category->label() => null]" />
@endsection

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        <section class="panel stack" aria-labelledby="suggest-title">
            <h2 id="suggest-title">Suggested tax tag</h2>
            <form class="stack" method="post" action="{{ route('categories.tag.update', $category) }}" novalidate>
                @csrf
                @method('PUT')
                <div class="field">
                    <label for="c-tag">Suggested tax tag</label>
                    <select id="c-tag" name="tag" aria-describedby="c-tag-help{{ $errors->has('tag') ? ' c-tag-error' : '' }}" @error('tag') aria-invalid="true" @enderror>
                        <option value="">None</option>
                        @foreach ($tags as $tag)
                            <option value="{{ $tag->id }}" @selected((string) old('tag', $category->suggested_tax_tag_id) === (string) $tag->id)>{{ $tag->name }}@if ($tag->isRetired()) (retired)@endif</option>
                        @endforeach
                    </select>
                    <p class="help" id="c-tag-help">New transactions in this category are tagged when they are saved or imported, marked “by category”. Past ones only through the preview below.</p>
                    @error('tag')
                        <p class="error" id="c-tag-error">{{ $message }}</p>
                    @enderror
                </div>
                <div class="form-actions">
                    <button type="submit" class="button primary">Save</button>
                    <a class="button secondary" href="{{ route('categories.index') }}">Cancel</a>
                </div>
            </form>
        </section>

        @if ($category->suggestedTag !== null)
            <section class="panel stack" aria-labelledby="past-title">
                <div class="panel-heading"><div><p class="eyebrow">Preview, nothing changed yet</p><h2 id="past-title">Apply to past</h2></div></div>
                <form class="filters" method="get" action="{{ route('categories.tag', $category) }}" novalidate>
                    <div class="field">
                        <label for="c-from">From</label>
                        <input id="c-from" name="from" type="date" value="{{ $from }}">
                    </div>
                    <div class="filter-actions"><button type="submit" class="button secondary">Show</button></div>
                </form>
                @if ($past->isEmpty())
                    <p>No past transaction in {{ $category->label() }}{{ $from !== null ? ' from '.Show::day($from) : '' }} is without {{ $category->suggestedTag->name }}.</p>
                @else
                    <p>{{ Show::count($past->count(), 'past transaction') }} in {{ $category->label() }}{{ $from !== null ? ' from '.Show::day($from) : '' }} {{ $past->count() === 1 ? 'has' : 'have' }} no {{ $category->suggestedTag->name }} tag yet, {{ $pastTotal->formatSigned() }} in all:</p>
                    <div class="table-wrap">
                        <table class="stack-table">
                            <caption class="visually-hidden">Transactions the suggestion would tag</caption>
                            <thead><tr><th scope="col">Date</th><th scope="col">Payee</th><th scope="col">Account</th><th scope="col" class="numeric">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($past as $item)
                                    @php $t = $item instanceof App\Models\TransactionSplit ? $item->transaction : $item; @endphp
                                    <tr>
                                        <td data-label="Date"><time datetime="{{ Show::iso($t->date) }}">{{ Show::shortDay($t->date) }}</time></td>
                                        <td class="row-lead" data-label="Payee"><a href="{{ route('transactions.edit', $t) }}">{{ $t->payee }}</a>@if ($item instanceof App\Models\TransactionSplit) <span class="meta">line {{ $item->position }}</span>@endif</td>
                                        <td data-label="Account">{{ $t->account->name }}</td>
                                        <td data-label="Amount" class="numeric main-amount"><span class="amount">{{ App\Money\Money::ofMinor($item->amount_minor)->formatSigned() }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="muted small">A transaction you removed the tag from is left out. Nothing changes until you press the button.</p>
                    <form method="post" action="{{ route('categories.tag.past', $category) }}">
                        @csrf
                        <input type="hidden" name="from" value="{{ $from }}">
                        <div class="form-actions"><button type="submit" class="button primary">Tag these {{ $past->count() }}</button></div>
                    </form>
                @endif
            </section>
        @endif
    </div>
@endsection
