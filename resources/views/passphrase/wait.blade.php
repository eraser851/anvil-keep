{{-- How long until another try is taken (Keep 0.7, H12; mockup documents-unlock-wrong). keep.js says when it is over. wait: seconds. --}}
@if ($wait > 0)
    <p class="help" role="status" data-wait="{{ $wait }}">The next try is possible in {{ App\Vault\UnlockRefused::time($wait) }}.</p>
@endif
