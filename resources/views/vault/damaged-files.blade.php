{{--
    Settings › Backups and Settings › Export, when a backup or an export stopped on a stored file
    that no longer matches its checksum (Keep 0.6, the damaged-document mark): what that file
    belongs to, looked up by Keep from its checksum, with a link to each, so it can be removed or
    its file added again. Put at the top of the page by App\Http\Middleware\NamesDamagedStoredFiles,
    next to the shared platform's own message, which names only the checksum.
      found  list of ['hash', 'users' => list of ['kind', 'label', 'url']]
--}}
<div class="notice warning stack-sm" role="status" data-damaged-files>
    <strong>The damaged file {{ count($found) === 1 ? 'belongs to' : 'files belong to' }}:</strong>
    <ul>
        @foreach ($found as $file)
            @forelse ($file['users'] as $user)
                <li><a href="{{ $user['url'] }}">{{ $user['label'] }}</a></li>
            @empty
                <li>No document or attachment in Keep uses the file {{ substr($file['hash'], 0, 12) }}…</li>
            @endforelse
        @endforeach
    </ul>
    <p>Open {{ count($found) === 1 ? 'it' : 'each' }} to remove it or add its file again; then backups and exports work again. Taxes › Documents lists every document or attachment that can't be opened.</p>
</div>
