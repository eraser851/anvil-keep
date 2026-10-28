@extends('anvil-ui::layouts.app')

{{--
    "Apply to past" (Keep 0.2, plan decision V6): what the rules that are on would change
    before anything changes; only what still needs a category or still shows the bank's
    name. A transfer is never made here.
--}}

@use('App\Support\Show')

@section('title', 'Apply the rules to the past')
@section('heading', 'Apply the rules to the past')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Rules' => route('rules.index'), 'Apply to past' => null]" />
@endsection

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        <section class="panel stack" aria-labelledby="apply-title">
            <h2 id="apply-title">{{ $changes === [] ? 'Nothing would change' : Show::count(count($changes), 'transaction').' would change' }}</h2>
            <p>Only transactions that still need a category, or still show the bank's name, change: {{ Show::count($names, 'payee') }} renamed and {{ Show::count($categoriesSet, 'category', 'categories') }} set. Anything you set yourself stays, and no transfer is made.</p>
            @if ($changes !== [])
                <div class="table-wrap">
                    <table class="stack-table">
                        <caption class="visually-hidden">What the rules would change</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Payee</th><th scope="col">Category</th><th scope="col">Rule</th></tr></thead>
                        <tbody>
                            @foreach (array_slice($changes, 0, 50) as $change)
                                @php $t = $change['transaction']; $d = $change['decision']; @endphp
                                <tr>
                                    <td data-label="Date"><time datetime="{{ Show::iso($t->date) }}">{{ Show::shortDay($t->date) }}</time></td>
                                    <td data-label="Payee">@if ($change['payee']){{ $t->payee }} → <strong>{{ $d->payee->set_payee }}</strong>@else{{ $t->payee }}@endif</td>
                                    <td data-label="Category">@if ($change['category'])<strong>{{ $d->category->category?->label() }}</strong>@else<span class="muted">As it is</span>@endif</td>
                                    <td data-label="Rule">{{ App\Support\Show::list(array_unique(array_filter([$change['payee'] ? $d->payee->name : null, $change['category'] ? $d->category->name : null]))) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (count($changes) > 50)
                    <p class="muted small">And {{ Show::count(count($changes) - 50, 'more') }}.</p>
                @endif
                <form method="post" action="{{ route('rules.apply.store') }}">
                    @csrf
                    <div class="form-actions">
                        <button type="submit" class="button primary">Apply to {{ Show::count(count($changes), 'transaction') }}</button>
                        <a class="button secondary" href="{{ route('rules.index') }}">Cancel</a>
                    </div>
                </form>
            @else
                <div class="form-actions"><a class="button secondary" href="{{ route('rules.index') }}">Back to the rules</a></div>
            @endif
        </section>
    </div>
@endsection
