@extends('anvil-ui::layouts.app')

{{--
    The essential categories (Keep 0.4, X4; mockup XM11): on first use the suggested set
    is ticked and nothing is marked until it is saved; afterwards, the categories marked
    now. A category added later isn't essential until it is marked here.
--}}

@section('title', 'Essential categories')
@section('heading', 'Essential categories')

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        <section class="panel stack" aria-labelledby="ess-title">
            <div class="panel-heading"><div><p class="eyebrow">Emergency fund</p><h2 id="ess-title">{{ $first ? 'Mark your essential categories' : 'Your essential categories' }}</h2></div></div>
            <p>The gauge counts money out in the categories you mark, plus your recurring payments into loans (a car payment), because a loan payment is a transfer and never shows as spending. Card payments aren't added: a card's spending is already in its categories.</p>
            @if ($first)
                <p><strong>A suggested set is ticked. Nothing is marked until you save,</strong> and a category you add later isn't essential until you mark it.</p>
            @endif
            <form method="post" action="{{ route('gauge.essential.store') }}" class="stack">
                @csrf
                <div class="form-grid">
                    @foreach ($groups as $group)
                        <fieldset class="choice-list">
                            <legend>{{ $group->name }}</legend>
                            @foreach ($group->categories as $category)
                                <label class="choice" for="ess-{{ $category->id }}"><input id="ess-{{ $category->id }}" type="checkbox" name="essential[]" value="{{ $category->id }}" @checked(isset($marked[$category->id]))><span>{{ $category->name }}</span></label>
                            @endforeach
                        </fieldset>
                    @endforeach
                </div>
                <div class="form-actions">
                    <button type="submit" class="button primary">{{ $first ? 'Save these as essential' : 'Save' }}</button>
                    <a href="{{ route('plan') }}">{{ $first ? 'Not now' : 'Cancel' }}</a>
                </div>
            </form>
        </section>
    </div>
@endsection
