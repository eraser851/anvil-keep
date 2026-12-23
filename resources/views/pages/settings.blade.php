@extends('anvil-ui::layouts.app')

@section('title', 'Settings')
@section('eyebrow', 'Settings')
@section('heading', 'Settings')

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        <div class="grid-2">
            @can('manage-general')
                <section class="panel stack" aria-labelledby="general-title">
                    <div class="panel-heading"><div><p class="eyebrow">General</p><h2 id="general-title">Time zone</h2></div></div>
                    <p>The time zone decides what "today" and "this month" are: a new transaction's date, bills due today, and the budget's month. Your dates themselves never change.</p>
                    <div class="form-actions"><a class="button secondary" href="{{ route('general.edit') }}">General settings</a></div>
                </section>
            @endcan

            @can('manage-security')
                <section class="panel stack" aria-labelledby="security-title">
                    <div class="panel-heading"><div><p class="eyebrow">Security</p><h2 id="security-title">The app lock</h2></div></div>
                    <p>After a number of minutes without use, the next page asks for your password again. Off unless you turn it on.</p>
                    <div class="form-actions"><a class="button secondary" href="{{ route('security.edit') }}">Security settings</a></div>
                </section>
            @endcan

            <section class="panel stack" aria-labelledby="appearance-title">
                <div class="panel-heading"><div><p class="eyebrow">Appearance</p><h2 id="appearance-title">Light or dark, theme and fonts</h2></div></div>
                <p>The twelve themes and Custom, each with a light and a dark mode, and the fonts. Your choice is kept in this browser.</p>
                <div class="form-actions"><a class="button secondary" href="{{ route('appearance.edit') }}">Appearance settings</a></div>
            </section>

            @can('manage-branding')
                <section class="panel stack" aria-labelledby="household-title">
                    <div class="panel-heading"><div><p class="eyebrow">Household</p><h2 id="household-title">Name, logo and accent color</h2></div></div>
                    <p>The household's name, shown at the top of Home, and an optional logo and accent color.</p>
                    <div class="form-actions"><a class="button secondary" href="{{ route('branding.edit') }}">Household settings</a></div>
                </section>
            @endcan

            @can('manage-household')
                <section class="panel stack" aria-labelledby="people-title">
                    <div class="panel-heading"><div><p class="eyebrow">People</p><h2 id="people-title">Who can sign in</h2></div></div>
                    <p>The people who share this household's money: each with their own password, what each may see and change, and what each did.</p>
                    <div class="form-actions"><a class="button secondary" href="{{ route('people.index') }}">People settings</a></div>
                </section>
            @endcan

            @can('manage-household')
                <section class="panel stack" aria-labelledby="passphrase-title">
                    <div class="panel-heading"><div><p class="eyebrow">Documents passphrase</p><h2 id="passphrase-title">A passphrase for the documents</h2></div></div>
                    <p>Tax documents and files attached to transactions open only after a passphrase, even for someone who has a copy of the data folder. Off unless you turn it on.</p>
                    <div class="form-actions"><a class="button secondary" href="{{ route('passphrase.show') }}">Documents passphrase settings</a></div>
                </section>
            @endcan

            @can('manage-backups')
                <section class="panel stack" aria-labelledby="backups-title">
                    <div class="panel-heading"><div><p class="eyebrow">Backups</p><h2 id="backups-title">Encrypted backups</h2></div></div>
                    <p>A backup of everything in Keep, encrypted with your backup key, every day and whenever you ask. A backup is restored on a new install's setup page.</p>
                    <div class="form-actions"><a class="button secondary" href="{{ route('backups.show') }}">Backup settings</a></div>
                </section>
            @endcan

            @can('manage-updates')
                <section class="panel stack" aria-labelledby="updates-title">
                    <div class="panel-heading"><div><p class="eyebrow">Updates</p><h2 id="updates-title">This version and updates</h2></div></div>
                    <p>Install a newer version of the desktop app from an update package you downloaded. Keep never checks for updates by itself.</p>
                    <div class="form-actions"><a class="button secondary" href="{{ route('updates.show') }}">Update settings</a></div>
                </section>
            @endcan

            <section class="panel stack" aria-labelledby="payees-title">
                <div class="panel-heading"><div><p class="eyebrow">Imports</p><h2 id="payees-title">Tidy payee names</h2></div></div>
                <p>On import, Keep cleans the bank's text into a payee: <q>COSTCO WHSE #0123 SAN LEANDRO CA</q> becomes <q>Costco Whse</q>. The bank's text is always kept beside it.</p>
                @can('change-household')
                <form class="stack-sm" method="post" action="{{ route('settings.payees') }}">
                    @csrf
                    <input type="hidden" name="tidy" value="0">
                    <label class="choice"><input type="checkbox" name="tidy" value="1" @checked($tidy)><span>Tidy each new payee</span></label>
                    <div class="form-actions"><button type="submit" class="button secondary">Save</button></div>
                </form>
                @if ($untidy > 0)
                    <form method="post" action="{{ route('settings.payees.tidy') }}">
                        @csrf
                        <p class="muted small">{{ App\Support\Show::count($untidy, 'transaction still shows', 'transactions still show') }} the bank's text as the payee. Existing payees change only if you ask; names you gave stay.</p>
                        <div class="form-actions"><button type="submit" class="button secondary">Tidy {{ $untidy === 1 ? 'it' : 'those '.number_format($untidy) }}</button></div>
                    </form>
                @endif
                @else
                    <p>Each new payee is {{ $tidy ? 'tidied' : 'left as the bank wrote it' }}.</p>
                @endcan
            </section>

            @can('manage-export')
                <section class="panel stack" aria-labelledby="export-title">
                    <div class="panel-heading"><div><p class="eyebrow">Export</p><h2 id="export-title">Everything in one file</h2></div></div>
                    <p>Download everything in this install as one ZIP file, to bring into another install of the same version.</p>
                    <div class="form-actions"><a class="button secondary" href="{{ route('export.show') }}">Export settings</a></div>
                </section>
            @endcan

            <section class="panel stack" aria-labelledby="about-title">
                <div class="panel-heading"><div><p class="eyebrow">About</p><h2 id="about-title">Version, license and source</h2></div></div>
                <p>This version of Keep, its license, where its source code is, and the other projects it is built with.</p>
                <div class="form-actions"><a class="button secondary" href="{{ route('about.show') }}">About Keep</a></div>
            </section>
        </div>
    </div>
@endsection
