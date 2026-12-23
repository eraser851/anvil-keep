{{--
    "Whose accounts" (Keep 0.7, plan section B, H6; mockups accounts-whose and accounts-whose-luis):
    a plain GET form, so the choice is in the address. Not shown in a household of one.
      whose, whoseChoices  App\Http\Controllers\Concerns\ChoosesWhose
      route                this page's route name
      keep                 what else is in the address and stays: name => value (optional)
      say                  false where the page says in its own words what is counted (optional)
      more                 a sentence after those (optional)
--}}
@if ($whoseChoices !== [])
    <form class="whose-form no-print" method="get" action="{{ route($route) }}">
        @foreach ($keep ?? [] as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <div class="field">
            <label for="whose">Whose accounts</label>
            <select id="whose" name="whose">
                @foreach ($whoseChoices as $choice)
                    <option value="{{ $choice->key }}" @selected($choice->key === $whose->key)>{{ $choice->label }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="button secondary">Show</button>
    </form>
    @if (! $whose->isEveryone() && ($say ?? true))
        <p class="muted">Only {{ $whose->accountsOf() }} are counted. {{ $whose->elsewhere() }}@isset($more) {{ $more }}@endisset</p>
    @endif
@endif
