{{--
    Changing many transactions at once (plan item 8): tick them in the table, choose one
    category (Keep 0.3 adds a payee and a memo, WM24; an empty field changes nothing), apply. The table's boxes belong to this form through
    their form="..." attribute, so the bar works without the page script, which
    only keeps the count up to date (resources/js/keep.js).
      id          the form's id; the table names it in data-bulk-table
      categories  the choosable categories
      back        the address to come back to afterwards
    That is how the page arrives, and how it stays with no script: the bar open above the table. With
    the script, one quiet line stands in its place until something is ticked; then the bar is fixed to
    the bottom of the window (is-raised), so the rows being ticked don't move, and the last tick
    cleared takes it away. On a narrow or low window its fields fold behind "Choose what to change".
    It stays before the table in the page's order, so it is a few steps back from the first rows.
    Keep 0.6 adds "Tag": one tax tag added to or removed from every ticked transaction, set by you.
--}}
@php
    $bulkTags = App\Models\TaxTag::query()->whereNull('retired_at')->orderBy('position')->orderBy('id')->get();
@endphp
@can('change-household')
<p class="bulk-hint muted" data-bulk-hint="{{ $id }}" hidden>Tick transactions to sort them</p>
{{-- The one place that says the count aloud; outside the bar, which is hidden while nothing is ticked. --}}
<p class="visually-hidden" role="status" data-bulk-said="{{ $id }}"></p>
<form class="bulk-bar" id="{{ $id }}" aria-label="Sort the ticked transactions" method="post" action="{{ route('spending.categorize') }}" novalidate>
    @csrf
    <input type="hidden" name="back" value="{{ $back }}">
    <strong data-bulk-count data-bulk-none="Tick transactions to sort them">Tick transactions to sort them</strong>
    <button type="button" class="button secondary bulk-fold" data-bulk-fold aria-expanded="true">Choose what to change</button>
    <div class="bulk-field">
        <label for="{{ $id }}-category">Category</label>
        <select id="{{ $id }}-category" name="category">
            <option value="">Leave as it is</option>
            @include('partials.category-options', ['categories' => $categories, 'selected' => old('category')])
        </select>
    </div>
    {{-- Keep 0.3 (WM24): a payee and a memo too; an empty field changes nothing. --}}
    <div class="bulk-field">
        <label for="{{ $id }}-payee">Payee</label>
        <input id="{{ $id }}-payee" name="payee" type="text" value="{{ old('payee') }}" maxlength="200" autocomplete="off" placeholder="Leave as it is">
    </div>
    <div class="bulk-field">
        <label for="{{ $id }}-memo">Memo</label>
        <input id="{{ $id }}-memo" name="memo" type="text" value="{{ old('memo') }}" maxlength="500" autocomplete="off" placeholder="Leave as it is">
    </div>
    @if ($bulkTags->isNotEmpty())
        <div class="bulk-field">
            <label for="{{ $id }}-tag">Tag</label>
            <select id="{{ $id }}-tag" name="tax_tag" aria-describedby="{{ $id }}-tag-help">
                <option value="">Leave as it is</option>
                @foreach ($bulkTags as $tag)
                    <option value="{{ $tag->id }}" @selected((string) old('tax_tag') === (string) $tag->id)>{{ $tag->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="bulk-field">
            <label for="{{ $id }}-tag-do">Do</label>
            <select id="{{ $id }}-tag-do" name="tag_do">
                <option value="add" @selected(old('tag_do', 'add') === 'add')>Add it</option>
                <option value="remove" @selected(old('tag_do') === 'remove')>Remove it</option>
            </select>
        </div>
        <p class="help" id="{{ $id }}-tag-help">“Tag” adds or removes one tag on every ticked transaction, set “by you”. A split transaction is skipped (tag its lines on its page) and a transfer takes no tag; the result says how many were skipped and why.</p>
    @endif
    <button type="submit" class="button secondary" data-bulk-apply data-bulk-none="Apply to the ticked ones" @error('picked') aria-describedby="{{ $id }}-picked-error" @enderror>Apply to the ticked ones</button>
    <a href="{{ $back }}" data-bulk-clear>Clear selection</a>
    @error('picked')
        <p class="error" id="{{ $id }}-picked-error">{{ $message }}</p>
    @enderror
</form>
@endcan
