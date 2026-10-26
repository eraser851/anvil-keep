{{--
    Accounts to choose from, grouped by kind.
      accounts  the accounts (archived ones are listed under "Archived")
      selected  the chosen account id, or null
--}}
@php
    $selectedId = $selected === null || $selected === '' ? null : (int) $selected;
@endphp
@foreach (App\Accounts\AccountKind::cases() as $kind)
    @php $members = $accounts->filter(fn ($a) => $a->kind === $kind && ! $a->isArchived()); @endphp
    @if ($members->isNotEmpty())
        <optgroup label="{{ $kind->plural() }}">
            @foreach ($members as $account)
                <option value="{{ $account->id }}" @selected($selectedId === $account->id)>{{ $account->name }}</option>
            @endforeach
        </optgroup>
    @endif
@endforeach
@php $archived = $accounts->filter(fn ($a) => $a->isArchived()); @endphp
@if ($archived->isNotEmpty())
    <optgroup label="Archived">
        @foreach ($archived as $account)
            <option value="{{ $account->id }}" @selected($selectedId === $account->id)>{{ $account->name }}</option>
        @endforeach
    </optgroup>
@endif
