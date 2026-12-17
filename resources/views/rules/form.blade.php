@extends('anvil-ui::layouts.app')

{{--
    Adding or changing a rule (Keep 0.2, plan decision V6): what it looks for (the tidy
    payee or the bank's text; is, starts with or contains; optionally the account, money
    in or out, and an amount or a range), and what it sets (the payee, the category, or a
    transfer to one of your accounts).
--}}

@use('App\Models\Rule')
@use('App\Support\Show')

@section('title', $rule === null ? 'Add a rule' : $rule->name)
@section('heading', $rule === null ? 'Add a rule' : $rule->name)

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Rules' => route('rules.index'), ($rule === null ? 'Add one' : $rule->name) => null]" />
@endsection

@section('content')
    <div class="stack-lg narrow">
        @include('partials.status')

        <section class="panel" aria-label="The rule">
            <form class="stack-lg" method="post" action="{{ $rule === null ? route('rules.store') : route('rules.update', $rule) }}" novalidate>
                @csrf
                @if ($rule !== null)
                    @method('PUT')
                @endif
                <input type="hidden" name="back" value="{{ $back }}">

                <x-anvil-ui::field name="name" label="Name" :optional="true" :value="$values['name']" help="Shown in the list and in the history of what it changes. The text it looks for, if blank." autocomplete="off" maxlength="100" />

                <fieldset class="stack">
                    <legend>When</legend>
                    <div class="form-grid">
                        <div class="field">
                            <label for="r-field">It looks at</label>
                            <select id="r-field" name="match_field">
                                <option value="{{ Rule::PAYEE }}" @selected($values['match_field'] === Rule::PAYEE)>The payee (its tidy name)</option>
                                <option value="{{ Rule::BANK }}" @selected($values['match_field'] === Rule::BANK)>The bank's text</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="r-op">And it</label>
                            <select id="r-op" name="match_op">
                                <option value="{{ Rule::IS }}" @selected($values['match_op'] === Rule::IS)>is</option>
                                <option value="{{ Rule::STARTS_WITH }}" @selected($values['match_op'] === Rule::STARTS_WITH)>starts with</option>
                                <option value="{{ Rule::CONTAINS }}" @selected($values['match_op'] === Rule::CONTAINS)>contains</option>
                            </select>
                        </div>
                        <x-anvil-ui::field name="match_text" label="This text" :value="$values['match_text']" help="Capitals don't matter." autocomplete="off" maxlength="255" required />
                    </div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="r-account">In</label>
                            <select id="r-account" name="account">
                                <option value="">Any account</option>
                                @include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['account']])
                            </select>
                        </div>
                        <div class="field">
                            <label for="r-direction">Money</label>
                            <select id="r-direction" name="direction">
                                <option value="" @selected($values['direction'] === '' || $values['direction'] === null)>In or out</option>
                                <option value="out" @selected($values['direction'] === 'out')>Money out</option>
                                <option value="in" @selected($values['direction'] === 'in')>Money in</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="r-min">Amount from <span class="muted">(optional)</span></label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="r-min" name="amount_min" type="text" inputmode="decimal" value="{{ $values['amount_min'] }}" placeholder="0.00" autocomplete="off" @error('amount_min') aria-invalid="true" aria-describedby="r-min-error" @enderror></div>
                            @error('amount_min')<p class="error" id="r-min-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="r-max">Amount up to <span class="muted">(optional)</span></label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="r-max" name="amount_max" type="text" inputmode="decimal" value="{{ $values['amount_max'] }}" placeholder="0.00" autocomplete="off" @error('amount_max') aria-invalid="true" aria-describedby="r-max-error" @enderror></div>
                            @error('amount_max')<p class="error" id="r-max-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </fieldset>

                <fieldset class="stack">
                    <legend>Then</legend>
                    <div class="form-grid">
                        <x-anvil-ui::field name="set_payee" label="Set the payee to" :optional="true" :value="$values['set_payee']" autocomplete="off" maxlength="255" />
                        <div class="field">
                            <label for="r-category">Set the category to</label>
                            <select id="r-category" name="set_category">
                                <option value="">Leave it</option>
                                @include('partials.category-options', ['categories' => $categories, 'selected' => $values['set_category']])
                            </select>
                        </div>
                        <div class="field">
                            <label for="r-transfer">Or mark it as a transfer to</label>
                            <select id="r-transfer" name="set_transfer" aria-describedby="r-transfer-help">
                                <option value="">Not a transfer</option>
                                @include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['set_transfer']])
                            </select>
                            <p class="help" id="r-transfer-help">Keep links it with the other side when it is in Keep, or adds the other side. A transfer takes no category.</p>
                        </div>
                        {{-- Keep 0.6 (Z4): the fourth action. --}}
                        <div class="field">
                            <label for="r-tag">Add a tag</label>
                            <select id="r-tag" name="set_tag" aria-describedby="r-tag-help">
                                <option value="">No tag</option>
                                @foreach ($tags as $tag)
                                    <option value="{{ $tag->id }}" @selected((string) $values['set_tag'] === (string) $tag->id)>{{ $tag->name }}@if ($tag->isRetired()) (retired)@endif</option>
                                @endforeach
                            </select>
                            <p class="help" id="r-tag-help">Marked “by rule” on the item. A tag you remove from an item is never added to it again by this rule.</p>
                        </div>
                    </div>
                </fieldset>

                <label class="choice"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($values['enabled'])><span>On <span class="help">A rule that is off keeps its place and sets nothing.</span></span></label>

                <label class="choice"><input type="checkbox" name="apply_past" value="1" @checked(old('apply_past'))><span>Also apply it to the past @isset($past)({{ Show::count($past, 'transaction') }} would change) @endisset<span class="help">Only what still needs a category or still shows the bank's name changes. Anything you set yourself stays.</span></span></label>

                <div class="form-actions">
                    <button type="submit" class="button primary">{{ $rule === null ? 'Make it a rule' : 'Save the rule' }}</button>
                    <a class="button secondary" href="{{ route('rules.index') }}">Cancel</a>
                </div>
            </form>
        </section>

        @if (isset($did) && $did !== null)
            <section class="panel stack" aria-labelledby="did-title">
                <h2 id="did-title">What it did</h2>
                @forelse ($did['years'] as $year => $count)
                    <p>Added {{ $rule->tag?->name }} to {{ Show::count($count, 'item') }} in {{ $year }}.</p>
                @empty
                    <p>It hasn't added {{ $rule->tag?->name }} to anything yet.</p>
                @endforelse
                @foreach ($did['removed'] as $item)
                    <p class="muted">Removed by you from {{ $item }}: this rule won't add it there again.</p>
                @endforeach
            </section>
        @endif

        @if ($rule !== null)
            <section class="panel stack" aria-labelledby="delete-title">
                <h2 id="delete-title">Delete this rule</h2>
                <p>What it set stays as it is. The history keeps a record of the rule.</p>
                <form method="post" action="{{ route('rules.destroy', $rule) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button danger">Delete the rule</button>
                </form>
            </section>
        @endif
    </div>
@endsection
