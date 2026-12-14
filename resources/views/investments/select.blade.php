{{--
    A labelled select with its hint and its error, as x-anvil-ui::field is for an input
    (the id "field-{name}", the error tied by aria-describedby and aria-invalid).
      name, label     the field
      options         [value => label, ...], or [group label => [value => label, ...]] with $groups
      selected        the value chosen
      placeholder     a first, empty option (optional)
      help            a short hint (optional)
      optional        adds "(optional)" to the label
--}}
@php
    $id = 'field-'.str_replace('_', '-', $name);
    $help ??= null;
    $describedBy = trim(($help !== null ? $id.'-help ' : '').($errors->has($name) ? $id.'-error' : ''));
@endphp
<div class="field">
    <label for="{{ $id }}">{{ $label }}@if ($optional ?? false) <span class="muted">(optional)</span>@endif</label>
    <select id="{{ $id }}" name="{{ $name }}" @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if ($errors->has($name)) aria-invalid="true" @endif>
        @isset($placeholder)
            <option value="">{{ $placeholder }}</option>
        @endisset
        @if ($groups ?? false)
            @foreach ($options as $group => $inGroup)
                <optgroup label="{{ $group }}">
                    @foreach ($inGroup as $value => $text)
                        <option value="{{ $value }}" @selected((string) $selected === (string) $value)>{{ $text }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        @else
            @foreach ($options as $value => $text)
                <option value="{{ $value }}" @selected((string) $selected === (string) $value)>{{ $text }}</option>
            @endforeach
        @endif
    </select>
    @if ($help !== null)
        <p class="help" id="{{ $id }}-help">{{ $help }}</p>
    @endif
    @error($name)
        <p class="error" id="{{ $id }}-error">{{ $message }}</p>
    @enderror
</div>
