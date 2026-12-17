{{--
    The starter list of tax tags (Keep 0.6, plan section A, Z3): offered once, none ticked.
    The names are a decision, not a fact; none is a claim about what applies to anyone.
      names    the starter names not added yet
      offered  true the first time: "Offered once", with "Not now"
--}}
<section class="panel stack" aria-labelledby="starters-title">
    <div class="panel-heading"><div>@if ($offered)<p class="eyebrow">Offered once</p>@endif<h2 id="starters-title">Choose tags to start with</h2></div></div>
    <p>These are common things people gather for their preparer. Keep doesn't know whether any of them applies to you.</p>
    <form class="stack" method="post" action="{{ route('taxes.tags.starters') }}" novalidate>
        @csrf
        <fieldset class="stack-sm" aria-describedby="starters-help{{ $errors->has('starters') ? ' starters-error' : '' }}">
            <legend>Tags to add (none is ticked for you)</legend>
            @foreach ($names as $name)
                <label class="choice"><input type="checkbox" name="starters[]" value="{{ $name }}" @checked(in_array($name, (array) old('starters', []), true))><span>{{ $name }}</span></label>
            @endforeach
            <p class="help" id="starters-help">A tag is a label beside the category, meaning “I may want this at tax time”. You can rename or retire any of them later, and make your own.</p>
            @error('starters')
                <p class="error" id="starters-error">{{ $message }}</p>
            @enderror
        </fieldset>
        <div class="form-actions">
            <button type="submit" class="button primary">Add the ticked tags</button>
            <a class="button secondary" href="{{ route('taxes.tags') }}#make-title">Make your own</a>
            @if ($offered)
                <button type="submit" class="button secondary" form="not-now-form">Not now</button>
            @endif
        </div>
    </form>
    @if ($offered)
        <form id="not-now-form" method="post" action="{{ route('taxes.tags.not-now') }}">@csrf</form>
    @endif
</section>
