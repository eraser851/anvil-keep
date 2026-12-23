@extends('anvil-ui::layouts.app')

{{--
    Settings › People (Keep 0.7, plan section B; mockups people and people-empty): who can sign
    in, what each role can do, and three notes. The owner's alone.
      owner         the account made at setup
      people        the household's other people, those removed left out
      removed       those removed
      canSignIn     how many can, the owner counted
      lastSignedIn  user id => when
      chose         names of those who chose a password since this page was last opened
      now           this moment
--}}

@use('Anvil\Core\Clock')
@use('App\Support\Show')

@section('title', 'People')
@section('eyebrow', 'Settings')
@section('heading', 'People')

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        @foreach ($chose as $name)
            <div class="notice success" role="status"><strong>{{ $name }} has set a password.</strong> The one-time code no longer works.</div>
        @endforeach

        @if ($people->isEmpty())
            <x-empty-state illustration="first-run" title="Only you so far">
                Add the people who share this household's money. Each signs in with their own password, and every change says who made it.
                <x-slot:actions><a class="button primary" href="{{ route('people.create') }}">Add a person</a></x-slot:actions>
            </x-empty-state>
        @else
            <section class="panel" aria-labelledby="p-list">
                <div class="panel-heading"><div><p class="eyebrow">{{ $people->count() + 1 }} people, {{ $canSignIn }} can sign in</p><h2 id="p-list">People in this household</h2></div><a class="button primary" href="{{ route('people.create') }}">Add a person</a></div>
                <div class="table-wrap" role="region" aria-labelledby="p-cap" tabindex="0">
                    <table class="txn-table stack-table">
                        <caption id="p-cap" class="visually-hidden">The people who can sign in to this household's Keep</caption>
                        <thead><tr><th scope="col">Name</th><th scope="col">Signs in as</th><th scope="col">Role</th><th scope="col">Last signed in</th><th scope="col">Change</th></tr></thead>
                        <tbody>
                            <tr>
                                <th scope="row"><span class="payee">{{ $owner->name }}</span><span class="label-note">You. The owner is the account made at setup.</span></th>
                                <td data-label="Signs in as">{{ $owner->email }}</td>
                                <td data-label="Role"><span class="role-mark">Owner</span></td>
                                <td data-label="Last signed in">@isset($lastSignedIn[$owner->id])<time datetime="{{ Clock::local($lastSignedIn[$owner->id])->format('Y-m-d') }}">{{ Clock::local($lastSignedIn[$owner->id])->format('M j, Y') }}</time>@else<span class="muted">—</span>@endisset</td>
                                <td data-label="Change"><span class="muted">—</span></td>
                            </tr>
                            @foreach ($people as $person)
                                @include('people.row', ['person' => $person, 'last' => $lastSignedIn[$person->user_id] ?? null])
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if ($removed->isNotEmpty())
            <details class="disclosure">
                <summary>Removed ({{ $removed->count() }})</summary>
                <div class="stack">
                    <p class="muted">They can't sign in. Their names stay in the history, and their sign-in names stay theirs. Turn one on again from its “Change”.</p>
                    <div class="table-wrap" role="region" aria-labelledby="p-gone-cap" tabindex="0">
                        <table class="txn-table stack-table">
                            <caption id="p-gone-cap" class="visually-hidden">People removed from this household</caption>
                            <thead><tr><th scope="col">Name</th><th scope="col">Signs in as</th><th scope="col">Role</th><th scope="col">Last signed in</th><th scope="col">Change</th></tr></thead>
                            <tbody>
                                @foreach ($removed as $person)
                                    @include('people.row', ['person' => $person, 'last' => $lastSignedIn[$person->user_id] ?? null])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </details>
        @endif

        @include('people.roles')

        <ul class="how">
            <li>Keep sends no email. When you add a person you get a one-time code, and you hand it to them yourself.</li>
            <li>A person who is turned off can't sign in, and is signed out everywhere at once. Their name stays in the history.</li>
            <li>Removing a person keeps their name in the history and in “who made this change”; it never removes what they did.</li>
        </ul>
    </div>
@endsection
