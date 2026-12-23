{{-- "Lock the vault now" (Keep 0.7, mockup vault-on), here and on Taxes › Documents. --}}
<form method="post" action="{{ route('taxes.documents.lock') }}">
    @csrf
    <button type="submit" class="button secondary lock-button">{{ Anvil\Ui\Icon::svg('lock') }}Lock the vault now</button>
</form>
