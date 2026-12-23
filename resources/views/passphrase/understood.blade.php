{{-- The two words typed to go on (Keep 0.7, plan section C). They are the only box of these forms that is filled in again. --}}
<x-anvil-ui::field name="understood" label="Type “{{ App\Vault\Passphrase::UNDERSTAND }}” to show you've read the sentence in bold" :value="old('understood', '')" autocomplete="off" />
