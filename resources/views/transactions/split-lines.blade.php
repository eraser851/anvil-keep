{{--
    The lines of a split (Keep 0.2, plan decision V4; mockup transaction-split): each with
    a category (or "Needs a category"), an amount in the transaction's direction (a line
    the other way, a return at the till, is a minus amount) and a memo. The sum below says
    whether they add up; keep.js keeps it up to date as you type.
      rows        list of {category, amount, memo}
      categories  the choosable categories
      total       the transaction's amount (Money, signed)
      out         true for money out
      fixed       true to leave out "Add a line" and "Remove" (the rebalance step)
--}}
@php
    $fixed = $fixed ?? false;
    $sum = App\Money\Money::zero();
    foreach ($rows as $row) {
        try {
            $sum = $sum->plus(trim((string) $row['amount']) === '' ? App\Money\Money::zero() : App\Money\AmountParser::parse((string) $row['amount']));
        } catch (App\Money\AmountException) {
        }
    }
    $whole = $total->abs();
    $left = $whole->minus($sum);
    $currency = App\Money\Currency::current();
@endphp
<fieldset class="stack" data-split>
    <legend>Split into categories</legend>
    <p class="help">The lines must add up to the transaction exactly. A line can be money back too (a return at the till), as a minus amount here.</p>
    <div class="table-wrap">
        <table class="split-table stack-table">
            <caption class="visually-hidden">The split lines</caption>
            <thead><tr><th scope="col">Category</th><th scope="col">Amount, {{ $out ? 'money out' : 'money in' }}</th><th scope="col">Memo</th>@unless ($fixed)<th scope="col"><span class="visually-hidden">Remove</span></th>@endunless</tr></thead>
            <tbody>
                @foreach ($rows as $i => $row)
                    <tr>
                        <td data-label="Category"><div class="field"><label for="sl-cat-{{ $i }}" class="visually-hidden">Line {{ $i + 1 }} category</label><select id="sl-cat-{{ $i }}" name="lines[{{ $i }}][category]"><option value="">Needs a category</option>@include('partials.category-options', ['categories' => $categories, 'selected' => $row['category']])</select></div></td>
                        <td data-label="Amount"><div class="field"><label for="sl-amt-{{ $i }}" class="visually-hidden">Line {{ $i + 1 }} amount</label><div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim($currency->symbol) }}</span><input id="sl-amt-{{ $i }}" name="lines[{{ $i }}][amount]" type="text" inputmode="decimal" value="{{ $row['amount'] }}" placeholder="0.00" autocomplete="off" data-split-amount></div></div></td>
                        <td data-label="Memo"><div class="field"><label for="sl-memo-{{ $i }}" class="visually-hidden">Line {{ $i + 1 }} memo</label><input id="sl-memo-{{ $i }}" name="lines[{{ $i }}][memo]" type="text" value="{{ $row['memo'] }}" placeholder="Optional" autocomplete="off" maxlength="2000"></div></td>
                        @unless ($fixed)
                            <td class="actions-cell"><div class="row-actions"><button type="submit" name="line_action" value="remove-{{ $i }}" class="button secondary small" formnovalidate>Remove<span class="visually-hidden"> line {{ $i + 1 }}</span></button></div></td>
                        @endunless
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @unless ($fixed)
        <div class="cluster"><button type="submit" name="line_action" value="add" class="button secondary" formnovalidate>Add a line</button></div>
    @endunless
    <div class="split-sum" aria-live="polite" data-split-sum data-total="{{ $whole->toPlainString() }}" data-currency-symbol="{{ $currency->symbol }}" data-currency-digits="{{ $currency->digits }}">
        <span>Lines: <strong data-split-lines>{{ $sum->formatUnsigned() }}</strong></span>
        <span>Transaction: <strong>{{ $whole->formatUnsigned() }}</strong></span>
        <span data-split-left>@if ($left->isZero())Left to split: <strong>{{ App\Money\Money::zero()->formatUnsigned() }}</strong>@else<span class="left-over">{{ $left->isPositive() ? 'Short' : 'Over' }} by {{ $left->abs()->formatUnsigned() }}</span>@endif</span>
    </div>
</fieldset>
