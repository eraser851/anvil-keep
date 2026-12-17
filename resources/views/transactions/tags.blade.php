{{--
    Tax tags on a transaction's page (Keep 0.6, plan section A; mockups txn-tags,
    txn-split-tags, txn-moved). Inside the transaction's form, saved with it:
      - a transaction that isn't split: one checkbox per tag (Z6), each tag added by a rule
        or a category saying so;
      - a split one: the same, per line ("Line 1 (Health › Pharmacy, $29.15): tax tags");
      - being split for the first time with tags on it: which lines take each tag (all by default);
      - with tags on it: "Count it in", the year before, of or after its date, and the reason (Z5).
    A transfer and the cash of a buy or a sale take no tag, so they show none.
      - a payment recorded from it, or "Record as a payment" for money out tagged as an
        estimated payment that no payment names (Keep 0.6, step 8; mockup payment-record).
      tagging  App\Http\Controllers\TransactionController::tagging()
--}}
@use('App\Support\Show')
@use('App\Models\TaxTagLink')
@php
    $by = static fn (TaxTagLink $l): string => match ($l->set_by) {
        TaxTagLink::BY_RULE => 'Added by the rule “'.($l->rule?->name ?? 'since deleted').'”',
        TaxTagLink::BY_CATEGORY => 'Added by its category, '.($l->category?->label() ?? 'since deleted'),
        default => '',
    };
    $old = old('tags_for') !== null;
@endphp
@if ($tagging !== null)
    <input type="hidden" name="tags_for" value="{{ $tagging['for'] }}">

    @if ($tagging['for'] === 'whole')
        <fieldset class="stack-sm" aria-describedby="t-tags-help">
            <legend>Tax tags</legend>
            @if ($tagging['tags']->isEmpty())
                <p class="help">No tags yet. <a href="{{ route('taxes.tags') }}">Choose tags</a> on Taxes › Tags.</p>
            @else
                <div class="stack-sm">
                    @foreach ($tagging['tags'] as $tag)
                        @php $link = $tagging['links']->firstWhere('tax_tag_id', $tag->id); @endphp
                        <label class="choice"><input type="checkbox" name="tax_tags[]" value="{{ $tag->id }}" @checked($old ? in_array((string) $tag->id, (array) old('tax_tags', []), true) : $link !== null)><span>{{ $tag->name }}@if ($link !== null && $by($link) !== '') <span class="help">{{ $by($link) }}</span>@endif @if ($tag->isRetired()) <span class="help">Retired: it stays here until you untick it.</span>@endif</span></label>
                    @endforeach
                </div>
            @endif
            <p class="help" id="t-tags-help">Any number of tags; each counts the whole amount. Untick one and the rule never adds it to this transaction again.</p>
        </fieldset>
    @elseif ($tagging['for'] === 'lines')
        <div class="stack">
            <p class="help">On a split transaction the tags are on the lines, never on the whole. Each counts its line's amount.</p>
            @foreach ($tagging['lines'] as $line)
                @php $lineLinks = $tagging['lineLinks']->get($line->id, collect()); @endphp
                <fieldset class="stack-sm">
                    <legend>Line {{ $line->position }} ({{ $line->category?->label() ?? 'Needs a category' }}, {{ $line->amount()->abs()->format() }}): tax tags</legend>
                    @foreach ($tagging['tags'] as $tag)
                        @php $link = $lineLinks->firstWhere('tax_tag_id', $tag->id); @endphp
                        <label class="choice"><input type="checkbox" name="line_tags[{{ $line->position }}][]" value="{{ $tag->id }}" @checked($old ? in_array((string) $tag->id, (array) old('line_tags.'.$line->position, []), true) : $link !== null)><span>{{ $tag->name }}@if ($link !== null) <span class="help">{{ $link->set_by === TaxTagLink::BY_YOU ? 'Kept on this line by you' : $by($link) }}</span>@endif</span></label>
                    @endforeach
                </fieldset>
            @endforeach
        </div>
    @elseif ($tagging['for'] === 'spread')
        <fieldset class="stack-sm" aria-describedby="t-spread-help">
            <legend>Which lines take its tax tags</legend>
            <p class="help" id="t-spread-help">A split transaction's tags are on its lines. Every line takes them unless you untick it; a tag on no line is taken off.</p>
            @foreach ($tagging['links'] as $link)
                <div class="stack-sm">
                    <p class="field-label">{{ $link->tag->name }}</p>
                    <div class="choice-row">
                        @foreach ($tagging['positions'] as $position)
                            <label class="choice"><input type="checkbox" name="tag_lines[{{ $link->tax_tag_id }}][]" value="{{ $position }}" @checked($old ? in_array((string) $position, (array) old('tag_lines.'.$link->tax_tag_id, []), true) : true)><span>Line {{ $position }}</span></label>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </fieldset>
    @endif

    @if ($tagging['year'] !== null)
        @php $year = $tagging['year']; @endphp
        <fieldset class="stack-sm">
            <legend>Tax year</legend>
            @if ($year['moved'])
                <p class="help">Counts in {{ $year['year'] }}, moved from {{ $year['date_year'] }}. Shown on every screen that counts it and in the package.</p>
            @else
                <p class="help">Counts in {{ $year['year'] }}, the year of its date. Keep never moves an item by itself.</p>
            @endif
            <div class="form-grid">
                <div class="field">
                    <label for="t-tax-year">Count it in</label>
                    <select id="t-tax-year" name="tax_year">
                        @foreach ([$year['date_year'] - 1, $year['date_year'], $year['date_year'] + 1] as $choice)
                            <option value="{{ $choice }}" @selected((int) old('tax_year', $year['year']) === $choice)>{{ $choice }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="t-tax-reason">Reason (needed to move it)</label>
                    <input id="t-tax-reason" name="tax_reason" type="text" value="{{ old('tax_reason', $year['reason']) }}" maxlength="500" autocomplete="off" @error('tax_reason') aria-invalid="true" aria-describedby="t-tax-reason-error" @enderror>
                    @error('tax_reason')
                        <p class="error" id="t-tax-reason-error">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </fieldset>
    @endif

    @if ($tagging['payments']->isNotEmpty() || $tagging['payable'] !== [])
        <div class="stack-sm" data-tax-payment>
            <p class="field-label">Tax payment</p>
            @foreach ($tagging['payments'] as $payment)
                <p class="help">Recorded as a payment: <a href="{{ route('taxes.payments.edit', $payment) }}">{{ $payment->name() }}</a>, for {{ $payment->tax_year }}@if ($payment->transaction_split_id !== null) (a split line)@endif.</p>
            @endforeach
            @foreach ($tagging['payable'] as $row)
                <p class="help"><a href="{{ route('taxes.payments.create', $row['line'] === null ? ['transaction' => $transaction->id] : ['line' => $row['line']->id]) }}">Record as a payment{{ $row['line'] !== null ? ', line '.$row['line']->position : '' }}</a>: its date and amount are filled in.</p>
            @endforeach
        </div>
    @endif
@endif
