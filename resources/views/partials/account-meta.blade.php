{{--
    The small line under an account's name: "Northfield Credit Union · ending 4417 · last import today".
      account     the account
      lastImport  when it was last imported into, or null
      kind        true to start with the kind ("Credit card · ...")
--}}
@use('App\Support\Show')
@php
    $parts = [];
    if ($kind ?? false) {
        $parts[] = $account->kind->label();
    }
    $parts[] = $account->institution ?? ($account->kind->value === 'cash' ? 'Cash' : 'No institution');
    if ($account->last_four !== null) {
        $parts[] = 'ending '.$account->last_four;
    }
    if (($lastImport ?? null) !== null) {
        $parts[] = 'last import '.Show::relativeDay($lastImport);
    }
@endphp
<span class="meta">{{ implode(' · ', $parts) }}</span>
