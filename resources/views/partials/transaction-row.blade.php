{{--
    One row of a transaction list (Spending, an account's page).
      transaction  the transaction
      bulk         the bulk bar's form id, for the box that ticks it (no box for a viewer, Keep 0.7)
      balance      the balance after it (an account's page), or null for the Account column
      single       true when the list is one account's: a transfer is then its own side,
                   with its sign and "To" or "From" the other account (mockup question KM1)
    Across all accounts a transfer shows once, with both accounts and no sign, and takes
    no box: a transfer takes no category.
--}}
@use('App\Support\Show')
@php
    $t = $transaction;
    $peer = $t->peer;
    $transfer = $t->isTransfer();
@endphp
<tr @class(['is-transfer' => $transfer])>
    @can('change-household')
    <td class="col-select">
        @unless ($transfer)
            <input type="checkbox" name="picked[]" value="{{ $t->id }}" form="{{ $bulk }}" aria-label="Select {{ $t->payee }}, {{ Show::monthDay($t->date) }}" @checked(in_array((string) $t->id, (array) old('picked', []), true))>
        @endunless
    </td>
    @endcan
    <td class="col-date"><time datetime="{{ Show::iso($t->date) }}">{{ Show::monthDay($t->date) }}</time></td>
    <td class="col-payee">
        <span class="payee"><a href="{{ route('transactions.edit', $t) }}">{{ $t->payee }}</a></span>
        @if ($transfer && $single && $peer !== null)
            <span class="memo">{{ $t->amount()->isNegative() ? 'To' : 'From' }} {{ $peer->account->name }}</span>
        @elseif ($t->memo !== null)
            <span class="memo">{{ $t->memo }}</span>
        @endif
    </td>
    <td class="col-category">
        @if ($transfer)
            <span class="status neutral chip">Transfer</span>
        @elseif ($t->relationLoaded('splits') && $t->splits->isNotEmpty())
            <span class="status neutral chip">Split</span>
            <span class="cat-text">{{ $t->splits->map(fn ($l) => $l->category?->name ?? 'Needs a category')->unique()->implode(', ') }}</span>
        @elseif ($t->category !== null)
            <span class="cat-text">{{ $t->category->label() }}</span>
        @elseif ($t->isTradeLeg())
            {{-- Keep 0.5 (mockup YM33): a buy's, a sale's or a reinvestment's cash, left out of spending as a transfer is. --}}
            <span class="status neutral chip">Investment leg</span>
        @else
            <span class="status warning chip warn">Needs a category</span>
        @endif
        {{-- Keep 0.6: a small mark for its tax tags, on it or on its lines, with who set each. --}}
        @php
            $marks = $transfer ? collect() : ($t->relationLoaded('tagLinks') ? $t->tagLinks : collect())
                ->concat($t->relationLoaded('splits') ? $t->splits->flatMap(fn ($l) => $l->relationLoaded('tagLinks') ? $l->tagLinks : collect()) : collect());
        @endphp
        @if ($marks->isNotEmpty())
            <span class="memo">{{ $marks->map(fn ($l) => $l->tag->name.', by '.match ($l->set_by) { 'rule' => 'rule', 'category' => 'category', default => 'you' })->unique()->implode('; ') }}</span>
        @endif
    </td>
    @if ($balance === null)
        <td class="col-account">
            @if ($transfer && ! $single && $peer !== null)
                {{ $t->account->name }} <span class="transfer-arrow" aria-hidden="true"></span><span class="visually-hidden">to</span> {{ $peer->account->name }}
            @else
                {{ $t->account->name }}
            @endif
        </td>
    @endif
    <td class="col-amount">
        @if ($transfer && ! $single)
            <span class="amount amount-transfer">{{ $t->amount()->formatUnsigned() }}</span>
        @else
            <span class="amount">{{ $t->amount()->formatSigned() }}</span>
        @endif
    </td>
    @if ($balance !== null)
        <td class="col-balance"><span class="visually-hidden">Balance after: </span><span class="amount">{{ $balance->format() }}</span></td>
    @endif
</tr>
