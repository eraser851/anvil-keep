{{--
    The rule offer (Keep 0.2, plan decision V6; mockup question VM12): shown once, after
    you rename a payee or choose a category by hand, with how many others match and what
    they still need. "Also apply it" is not ticked; nothing becomes a rule until you say so.
      offer        RuleService::offer()
      transaction  the transaction just changed
      back         where to come back to afterwards
--}}
@use('App\Support\Show')
@php
    $others = count($offer['others']);
    $what = [];
    if ($offer['payee'] !== null) {
        $what[] = 'set the payee to <strong>'.e($offer['payee']).'</strong>';
    }
    if ($offer['category'] !== null) {
        $what[] = ($what === [] ? 'set the category to ' : 'the category to ').'<strong>'.e($offer['category']->label()).'</strong>';
    }
    $applies = [];
    if ($offer['payee'] !== null && $offer['bank_named'] > 0) {
        $applies[] = 'rename '.($offer['bank_named'] === $others ? 'them' : Show::count($offer['bank_named'], 'that still shows', 'that still show').' the bank\'s name').' '.$offer['payee'];
    }
    if ($offer['category'] !== null && $offer['need_category'] > 0) {
        $applies[] = 'give '.($offer['need_category'] === $others ? 'them' : 'the '.$offer['need_category'].' that need one').' '.$offer['category']->label();
    }
@endphp
<section class="panel offer" aria-labelledby="offer-title">
    <p class="eyebrow">A rule</p>
    <h2 id="offer-title">Do this for every {{ $offer['text'] }}?</h2>
    <p>A rule would {!! implode(' and ', $what) !!} whenever the {{ $offer['field'] === App\Models\Rule::PAYEE ? 'payee' : 'bank\'s text' }} is <q>{{ $offer['text'] }}</q>@if ($offer['field'] === App\Models\Rule::PAYEE && $transaction->bank_text !== null) (the bank writes <q>{{ $transaction->bank_text }}</q>)@endif. The next import uses it, and the review shows <span class="status neutral chip">By rule</span> beside what it set.</p>
    @if ($others > 0)
        <p>{{ Show::count($others, 'other transaction matches', 'other transactions match') }}, from {{ Show::shortDay($offer['first']) }}. {{ $offer['need_category'] === 0 ? 'None needs a category' : Show::count($offer['need_category'], 'needs a category', 'need a category') }}; {{ $offer['bank_named'] === $others ? ($others === 1 ? 'it still shows' : 'all '.$others.' still show') : $offer['bank_named'].' still show' }} the bank's name.</p>
    @else
        <p>No other transaction matches yet.</p>
    @endif
    <form class="stack" method="post" action="{{ route('rules.store') }}" novalidate>
        @csrf
        <input type="hidden" name="back" value="{{ $back }}">
        <input type="hidden" name="name" value="{{ $offer['text'] }}">
        <input type="hidden" name="match_field" value="{{ $offer['field'] }}">
        <input type="hidden" name="match_op" value="{{ App\Models\Rule::IS }}">
        <input type="hidden" name="match_text" value="{{ $offer['text'] }}">
        <input type="hidden" name="set_payee" value="{{ $offer['payee'] }}">
        <input type="hidden" name="set_category" value="{{ $offer['category']?->id }}">
        @if ($applies !== [])
            <label class="choice"><input type="checkbox" name="apply_past" value="1"><span>Also apply it to those {{ $others }}: {{ implode(' and ', $applies) }} <span class="help">Only what still needs a category or still shows the bank's name changes. Anything you set yourself stays.</span></span></label>
        @endif
        <div class="form-actions">
            <button type="submit" class="button primary">Make it a rule</button>
            <a class="button secondary" href="{{ $back }}">Not now</a>
        </div>
    </form>
</section>
