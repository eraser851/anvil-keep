{{--
    A choice of one of a CSV file's columns.
      id, name, label  the field
      names            the file's column names
      value            the column chosen, or ""
      optional         true to offer "None"
--}}
<div class="field">
    <label for="{{ $id }}">{{ $label }}@if ($optional ?? false) <span class="muted">(optional)</span>@endif</label>
    <select id="{{ $id }}" name="{{ $name }}" @error($name) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror>
        @if ($optional ?? false)
            <option value="" @selected($value === '')>None</option>
        @elseif ($value === '')
            <option value="" selected>Choose a column</option>
        @endif
        @foreach ($names as $column)
            <option value="{{ $column }}" @selected($value === $column)>{{ $column }}</option>
        @endforeach
    </select>
    @error($name)
        <p class="error" id="{{ $id }}-error">{{ $message }}</p>
    @enderror
</div>
