@extends('anvil-ui::layouts.app')

{{--
    Asking first, before the backups from before the passphrase are removed (Keep 0.7, plan section C, H14).
    They go for good, so each is named.
      older         list of Anvil\Platform\Backup\BackupFile, newest first
      hasBackupKey  whether a backup can be made at all
--}}

@use('Anvil\Platform\Backup\BackupFormat')
@use('App\Support\Show')

@php($count = count($older))

@section('title', 'Remove the backups from before the passphrase')
@section('eyebrow')
    <x-crumbs :trail="['Settings' => route('settings'), 'Documents passphrase' => route('passphrase.show'), 'Older backups' => null]" />
@endsection
@section('heading', 'Documents passphrase')

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')
        <section class="panel stack" aria-labelledby="v-remove">
            <div class="panel-heading"><div><h2 id="v-remove">Remove {{ Show::count($count, 'older backup') }}?</h2></div></div>
            <p>{{ $count === 1 ? 'It was' : 'They were' }} made before the passphrase was turned on, so {{ $count === 1 ? 'it carries' : 'they carry' }} the key that opens the documents, inside the backup's own encryption. If you keep {{ $count === 1 ? 'it' : 'them' }}, whoever has one and its backup key can open the documents in it without the passphrase.</p>
            <ul class="stack-sm" data-older>
                @foreach ($older as $file)
                    <li>{{ Show::moment($file->time) }}, {{ BackupFormat::size($file->bytes) }} <span class="label-note breaks">{{ $file->name }}</span></li>
                @endforeach
            </ul>
            <p>Before anything is removed, Keep opens and checks a backup made since; if there is none, it makes one now. {{ $count === 1 ? 'The older one is' : 'The older ones are' }} then deleted from the backups folder for good. Copies kept anywhere else stay as they are: remove those yourself.</p>
            @if ($hasBackupKey)
                <form method="post" action="{{ route('passphrase.older-backups.remove') }}">
                    @csrf
                    @method('DELETE')
                    <div class="form-actions"><button type="submit" class="button danger">Remove {{ $count === 1 ? 'it' : 'all '.$count }}</button><a href="{{ route('passphrase.show') }}">Keep {{ $count === 1 ? 'it' : 'them' }}</a></div>
                </form>
            @else
                <p class="notice warning" role="note">No backup key is set, so no backup can be made or checked, and nothing is removed until one is. <a href="{{ route('backups.show') }}">Set a backup key in Settings › Backups</a>.</p>
                <p><a href="{{ route('passphrase.show') }}">Back</a></p>
            @endif
        </section>
    </div>
@endsection
