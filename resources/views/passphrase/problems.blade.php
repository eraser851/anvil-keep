{{--
    "There is a problem." above a passphrase form (Keep 0.7; mockups vault-setup-short, vault-recovery-wrong
    and documents-unlock-wrong): each message named by its box and linked to it. Only the first sentence of a
    refusal that also says how long to wait: the box says the rest.
      labels  field => what its box is called
      wrong   field => message, when the page is itself the answer to the form (else the session's errors)
--}}
@php
    $wrong ??= collect($labels)->map(static fn (string $label, string $field): string => $errors->first($field))->filter()->all();
@endphp
@if ($wrong !== [])
    <div class="notice danger error-summary" role="alert">
        <strong>There is a problem.</strong>
        <ul>
            @foreach ($labels as $field => $label)
                @isset($wrong[$field])
                    <li><a href="#field-{{ str_replace('_', '-', $field) }}">{{ $label }}: {{ Illuminate\Support\Str::before($wrong[$field], ' Wait ') }}</a></li>
                @endisset
            @endforeach
        </ul>
    </div>
@endif
