{{--
    The rule offer after a change by hand (Keep 0.2, plan decision V6; mockup question
    VM12), on the page you come back to: worked out from the change the session names.
--}}
@php
    $flash = session('rule_offer');
    $offerTransaction = is_array($flash) ? App\Models\Transaction::query()->find($flash['transaction'] ?? 0) : null;
    $ruleOffer = $offerTransaction === null ? null : app(App\Rules\RuleService::class)->offer($offerTransaction, (bool) ($flash['payee'] ?? false), (bool) ($flash['category'] ?? false));
@endphp
@if ($ruleOffer !== null && Gate::allows('change-household'))
    @include('transactions.rule-offer', ['offer' => $ruleOffer, 'transaction' => $offerTransaction, 'back' => request()->fullUrl()])
@endif
