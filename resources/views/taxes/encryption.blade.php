{{--
    What the vault's encryption does, and doesn't (Keep 0.6, plan section B; mockup
    documents-first), said plainly and claiming nothing more than is true.
      first       true before the first document (the panel leads the page)
      passphrase  "off", "locked" or "unlocked" (Keep 0.7): what it does not protect against depends on it
--}}
<section class="panel stack" aria-labelledby="enc" data-encryption>
    <div class="panel-heading"><div>@if ($first ?? false)<p class="eyebrow">Before your first document</p>@endif<h2 id="enc" tabindex="-1">What the encryption does, and doesn't</h2></div></div>
    <p><strong>Every document is encrypted before it is written to the data folder.</strong> A copied, synced or indexed document file is unreadable on its own.</p>
    @if ($passphrase === 'off')
        <p><strong>What it doesn't protect against:</strong> someone who can read the whole data folder, as the key that opens the documents is kept in that folder too (unless this install's application key is set outside it), or anyone using Keep while you are signed in. The app lock (Settings › Security) helps with the second.@can('manage-household') A passphrase helps with the first: <a href="{{ route('passphrase.show') }}">Settings › Documents passphrase</a>.@endcan</p>
        <p class="muted">No preview is made, so nothing decrypted is written to disk. Backups hold the documents encrypted, as they are stored here, never a decrypted copy; a backup also holds the key that opens them, inside the backup's own encryption, so that a restore into a new install can open them. An export holds them encrypted and without that key.</p>
    @else
        <p><strong>A documents passphrase is on.</strong> The key that opens the documents is kept behind it, so someone who can read the whole data folder can't open them without the passphrase or the recovery key.@can('manage-household') It is changed in <a href="{{ route('passphrase.show') }}">Settings › Documents passphrase</a>.@endcan</p>
        <p><strong>What it doesn't protect against:</strong> anyone using Keep while the vault is unlocked, and someone who reads what isn't a file: the documents' titles, kinds and who sent them, and your accounts and transactions.</p>
        <p class="muted">No preview is made, so nothing decrypted is written to disk. Backups and exports hold the documents encrypted, as they are stored here. A backup made while the passphrase is on doesn't hold the key that opens them: after a restore, the passphrase or the recovery key does.</p>
    @endif
</section>
