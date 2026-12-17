@extends('anvil-ui::layouts.app')

{{-- A tax tag's name, purpose and note (Keep 0.6, plan section A). The purpose only decides where its total appears. --}}

@section('title', 'Edit '.$tag->name)
@section('heading', 'Edit '.$tag->name)

@section('eyebrow')
    <x-crumbs :trail="['Taxes' => route('taxes'), 'Tags' => route('taxes.tags'), $tag->name => null]" />
@endsection

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg form-narrow">
        @include('partials.status')

        <section class="panel">
            <form class="stack" method="post" action="{{ route('taxes.tags.update', $tag) }}" novalidate>
                @csrf
                @method('PUT')
                @include('taxes.tag-fields', ['values' => $values, 'purposes' => $purposes, 'prefix' => 'te'])
                <div class="form-actions">
                    <button type="submit" class="button primary">Save the tag</button>
                    <a class="button secondary" href="{{ route('taxes.tags') }}">Cancel</a>
                </div>
            </form>
        </section>
    </div>
@endsection
