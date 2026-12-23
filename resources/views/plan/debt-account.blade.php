{{--
    A loan's or a card's terms on its page (Keep 0.4, X10 to X13; mockup XM34): the
    promotion notice, its place in the plan tracked, next month's minimum worked out from
    its terms, the terms as typed, and "Update to the statement's balance".
      account   the account
      debt      DebtController::accountPanel()
--}}
@use('App\Http\Controllers\DebtController')
@use('App\Plan\Debt\Planner')
@use('App\Plan\Debt\TermsText')
@use('App\Support\Month')
@use('App\Support\Show')
@php
    $terms = $debt['terms'];
    $in = $debt['inPlan'];
    $ref = $debt['reference'];
    $ordinal = fn (int $n) => $n.(in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
@endphp
@if ($terms?->promoUntil !== null)
    <div class="notice info" role="status"><strong>{{ TermsText::promotion($terms) }}, then {{ TermsText::percent($terms->aprMilli) }}.</strong> If this promotion has deferred interest, ask your lender: Keep doesn't model interest charged back.</div>
@endif
<section class="panel" aria-labelledby="debt-title">
    <div class="panel-heading">
        <div><p class="eyebrow">Debt</p><h2 id="debt-title">{{ $terms === null ? 'No terms yet' : 'Its terms, as you typed them' }}</h2></div>
        @unless ($account->isArchived())<x-change-link href="{{ route('plan.debt.terms', [$account, 'back' => 'account']) }}">{{ $terms === null ? 'Add its terms' : 'Change' }}<span class="visually-hidden"> {{ $account->name }}'s terms</span></x-change-link>@endunless
    </div>
    @if ($terms === null)
        <p>Its rate, how interest is worked, its minimum payment and its due day, from the statement or the loan papers. The debt planner needs them to put it in a plan.</p>
    @else
        <dl class="facts">
            <dt>Rate</dt><dd>{{ TermsText::rate($terms) }}</dd>
            @if ($terms->promoUntil !== null)<dt>Promotion</dt><dd>{{ TermsText::promotion($terms) }}</dd>@endif
            <dt>Can change</dt><dd>{{ $terms->rateCanChange ? 'Yes. The plan takes '.TermsText::percent($terms->aprMilli).' as constant.' : 'No' }}</dd>
            <dt>Minimum</dt><dd>{{ ucfirst(TermsText::minimum($terms)) }}@if ($ref !== null && $ref['minimum'] !== null) <span class="muted">({{ $ref['minimum']->format() }} for {{ Month::name($ref['month']) }}, worked out from them)</span>@endif</dd>
            <dt>Due</dt><dd>{{ $terms->dueDay === null ? 'Not typed' : ucfirst((string) TermsText::due($terms->dueDay)) }}</dd>
            <dt>In your plan</dt>
            <dd>
                @if ($in === null)
                    Not in the plan you track. <a href="{{ route('plan.debt') }}">The debt planner</a>
                @else
                    @if ($in['payoff'] !== null)Paid off {{ Month::label($in['payoff']) }}@else Not paid off at this payment @endif, {{ strtolower(Planner::orderLabel($in['plan']->order())) }}@if ($in['place'] !== null), {{ $ordinal($in['place']) }} in its order @endif. <a href="{{ route('plan.debt') }}">Planned against actual</a>
                @endif
            </dd>
        </dl>
    @endif
    @unless ($account->isArchived())
        <p class="muted small">When the bank's files carry the payments but not the interest, its balance falls by the whole payment. <x-change-link href="{{ route('accounts.statement', $account) }}">Update to the statement's balance</x-change-link></p>
    @endunless
</section>
