@extends('anvil-ui::layouts.app')

{{-- Settings › People › Add a person (Keep 0.7, mockups person-add and person-add-used). The answer to this form is the page with the code (people.code). --}}

@section('title', 'Add a person')
@section('eyebrow', 'Settings')
@section('heading', 'Add a person')

@section('content')
    <div class="stack-lg form-narrow">
        @if ($errors->any())
            <div class="notice danger error-summary" role="alert">
                <strong>There is a problem.</strong>
                <ul>
                    @foreach (['name' => 'Name', 'sign_in_name' => 'Sign-in name', 'role' => 'Role'] as $field => $label)
                        @error($field)<li><a href="#field-{{ str_replace('_', '-', $field) }}">{{ $label }}: {{ $message }}</a></li>@enderror
                    @endforeach
                </ul>
            </div>
        @endif

        <section class="panel" aria-labelledby="add">
            <div class="panel-heading"><div><p class="eyebrow"><a href="{{ route('people.index') }}">Settings › People</a></p><h2 id="add">Add a person</h2></div></div>
            <form method="post" action="{{ route('people.store') }}" class="stack" novalidate>
                @csrf
                <x-anvil-ui::field name="name" label="Name" :value="old('name', '')" autocomplete="off" maxlength="120" help="As it should appear in the history." required />
                <x-anvil-ui::field name="sign_in_name" label="Sign-in name" :value="old('sign_in_name', '')" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="190" help="What they type to sign in. A short name is enough; it doesn't have to be an email address, and Keep never writes to it." required />
                @include('people.role-choice', ['chosen' => old('role', 'member'), 'full' => true])
                <div class="form-actions"><button type="submit" class="button primary">Add and make a one-time code</button><a href="{{ route('people.index') }}">Cancel</a></div>
            </form>
        </section>
    </div>
@endsection
