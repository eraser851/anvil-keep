{{--
    Member or Viewer (Keep 0.7, mockups person-add and person-edit).
      chosen  the role chosen, "member" or "viewer"
      full    true where the longer words of Add a person are shown
--}}
<fieldset class="choice-list" @error('role') aria-describedby="field-role-error" @enderror>
    <legend>Role</legend>
    <label><input id="field-role" type="radio" name="role" value="member" @checked($chosen === 'member')> <span>Member</span><span class="muted">Sees everything; changes accounts, transactions, budgets, plans and taxes.@if ($full) Not the household's settings.@endif</span></label>
    <label><input type="radio" name="role" value="viewer" @checked($chosen === 'viewer')> <span>Viewer</span><span class="muted">Sees everything except the files in the vault; changes nothing.@if ($full) For a teenager, or a parent helping out.@endif</span></label>
    @error('role')
        <p class="error" id="field-role-error">{{ $message }}</p>
    @enderror
</fieldset>
