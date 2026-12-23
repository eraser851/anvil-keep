{{-- The recovery key in eight groups (Keep 0.7, mockup vault-recovery), each character by itself so that a screen reader spells it. recovery: App\Vault\RecoveryKey. --}}
<ol class="key-groups" aria-label="The recovery key, in eight groups of four">
    @foreach ($recovery->groups() as $i => $group)
        <li><span class="group-number">Group {{ $i + 1 }}</span>{!! implode('<span class="visually-hidden"> </span>', array_map(e(...), str_split($group))) !!}</li>
    @endforeach
</ol>
