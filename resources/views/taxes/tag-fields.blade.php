{{--
    A tax tag's fields: its name, its purpose and an optional note (Keep 0.6).
      values    name, purpose, note
      purposes  App\Taxes\TagPurpose::cases()
      prefix    the fields' id prefix
--}}
<div class="field">
    <label for="{{ $prefix }}-name">Name</label>
    <input id="{{ $prefix }}-name" name="name" type="text" value="{{ $values['name'] }}" maxlength="100" autocomplete="off" @error('name') aria-invalid="true" aria-describedby="{{ $prefix }}-name-error" @enderror>
    @error('name')
        <p class="error" id="{{ $prefix }}-name-error">{{ $message }}</p>
    @enderror
</div>
<div class="field">
    <label for="{{ $prefix }}-purpose">Purpose</label>
    <select id="{{ $prefix }}-purpose" name="purpose" aria-describedby="{{ $prefix }}-purpose-help{{ $errors->has('purpose') ? ' '.$prefix.'-purpose-error' : '' }}" @error('purpose') aria-invalid="true" @enderror>
        @foreach ($purposes as $purpose)
            <option value="{{ $purpose->value }}" @selected($values['purpose'] === $purpose->value)>{{ $purpose->label() }}</option>
        @endforeach
    </select>
    <p class="help" id="{{ $prefix }}-purpose-help">Decides only where its total appears on the Year tab and in the package.</p>
    @error('purpose')
        <p class="error" id="{{ $prefix }}-purpose-error">{{ $message }}</p>
    @enderror
</div>
<div class="field">
    <label for="{{ $prefix }}-note">Note (optional)</label>
    <input id="{{ $prefix }}-note" name="note" type="text" value="{{ $values['note'] }}" maxlength="2000" autocomplete="off">
</div>
