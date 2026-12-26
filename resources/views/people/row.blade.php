{{--
    One person of the list (Keep 0.7, mockup people).
      person  App\Models\HouseholdPerson
      last    when they last signed in, or null
      now     this moment
--}}
@use('App\Support\Show')
@php
    $name = $person->user->name;
    $waiting = $person->maySignIn() && $person->must_choose_password;
@endphp
<tr>
    <th scope="row"><span class="payee">{{ $name }}</span>
        @if ($waiting)
            <span class="label-note">{{ $person->codeRanOut($now) ? 'Their one-time code ran out. Make a new one.' : 'Has a one-time code, which works until '.Show::endedAt($person->code_expires_at).'.' }}</span>
        @endif
    </th>
    <td data-label="Signs in as">{{ $person->user->email }}</td>
    <td data-label="Role"><span @class(['role-mark off' => ! $person->maySignIn()])>{{ $person->role->label().match (true) { $person->removed_at !== null => ', removed', ! $person->active => ', turned off', default => '' } }}</span></td>
    <td data-label="Last signed in">@if ($last !== null)<time datetime="{{ Anvil\Core\Clock::local($last)->format('Y-m-d') }}">{{ Anvil\Core\Clock::local($last)->format('M j, Y') }}</time>@else Not yet @endif</td>
    <td data-label="Change"><span class="cluster"><a href="{{ route('people.edit', $person) }}">Change<span class="visually-hidden"> {{ $name }}</span></a> <a href="{{ route('people.history', $person) }}">What they did<span class="visually-hidden">, {{ $name }}</span></a></span></td>
</tr>
