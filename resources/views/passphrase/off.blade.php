@extends('anvil-ui::layouts.app')

{{--
    Settings › Documents passphrase while it is off (Keep 0.7, plan section C, H15; mockup vault-off):
    what it covers, what it doesn't, and what losing it means.
      status  App\Vault\PassphraseStatus
--}}

@section('title', 'Documents passphrase')
@section('eyebrow', 'Settings')
@section('heading', 'Documents passphrase')

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')
        <section class="panel stack" aria-labelledby="v-off">
            <div class="panel-heading"><div><p class="eyebrow">Off</p><h2 id="v-off">A passphrase for the documents</h2></div></div>
            <p>Today the vault's files are encrypted with a key kept in this install's data folder. Anyone who can read the whole data folder can open them. A passphrase moves that key behind something only you know.</p>
            <div class="covers">
                <div>
                    <h3>With a passphrase, these can't be opened without it</h3>
                    <ul>
                        <li>Tax documents in the vault</li>
                        <li>Files attached to transactions</li>
                        <li>Those files inside backups and exports</li>
                        <li>A copy of this computer's data folder, a synced folder, or a disk thrown away</li>
                    </ul>
                </div>
                <div>
                    <h3>These stay readable without it</h3>
                    <ul>
                        <li>Accounts, balances and transactions</li>
                        <li>Budgets, plans, investments and tax totals</li>
                        <li>Each document's title, kind and who sent it</li>
                        <li>Anything shown while Keep is unlocked, to whoever is at the computer</li>
                    </ul>
                </div>
            </div>
            <p>To protect everything, also turn on your computer's own disk encryption (BitLocker or device encryption on Windows, full-disk encryption on Linux).</p>
            <p class="key-loss">{{ App\Vault\Passphrase::KEY_LOSS }}</p>
            <div class="form-actions"><a class="button primary" href="{{ route('passphrase.create') }}">Set a passphrase</a></div>
        </section>
    </div>
@endsection
