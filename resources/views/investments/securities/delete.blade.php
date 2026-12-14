@extends('anvil-ui::layouts.app')

{{-- Deleting a security (Keep 0.5, step 8): only one no activity names and with no prices. --}}

@section('title', 'Delete '.$security->symbol.'?')
@section('heading', 'Delete '.$security->symbol.'?')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Securities' => route('plan.investments.securities'), $security->symbol => route('plan.investments.securities.edit', $security), 'Delete' => null]" />
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg narrow">
        @include('partials.status')
        <section class="panel stack" aria-label="The security to delete">
            <dl class="facts">
                <dt>Symbol</dt><dd><span class="sym">{{ $security->symbol }}</span></dd>
                <dt>Name</dt><dd>{{ $security->name }}</dd>
                <dt>Type</dt><dd>{{ $security->type->label() }}</dd>
            </dl>
            @if ($used > 0 || $priced)
                <div class="notice danger" role="alert"><strong>It can't be deleted</strong>{{ $used > 0 ? $security->symbol.' is named by '.App\Support\Show::count($used, 'investment activity', 'investment activities').'.' : $security->symbol.' has prices.' }} A security stays while anything names it.</div>
                <p><a class="button secondary" href="{{ route('plan.investments.securities.edit', $security) }}">Back</a></p>
            @else
                <p>Nothing names it. The change history keeps a record that it was deleted.</p>
                <form class="form-actions" method="post" action="{{ route('plan.investments.securities.destroy', $security) }}" novalidate>
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button danger">Delete security</button>
                    <a class="button secondary" href="{{ route('plan.investments.securities.edit', $security) }}">Keep it</a>
                </form>
            @endif
        </section>
    </div>
    @include('partials.advice-foot')
@endsection
