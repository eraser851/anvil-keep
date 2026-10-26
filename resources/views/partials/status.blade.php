{{--
    The notices at the top of a page: what the last action did (the session's
    "status"), and why something was refused (the "form" error: a reason from
    Keep's own rules, written to be shown as it is).
--}}
@if (session('status'))
    <div class="notice success" role="status">
        <strong>{{ session('status') }}</strong>
        @if (session('status_detail'))
            {{ session('status_detail') }}
        @endif
    </div>
@endif

@error('form')
    <div class="notice danger" role="alert">
        <strong>That didn't work</strong>
        {{ $message }}
    </div>
@enderror
