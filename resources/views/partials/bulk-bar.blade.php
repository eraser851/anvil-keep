{{--
    Categorizing many transactions at once (plan item 8): tick them in the table,
    choose one category, apply. The table's boxes belong to this form through
    their form="..." attribute, so the bar works without the page script, which
    only keeps the count up to date (resources/js/keep.js).
      id          the form's id; the table names it in data-bulk-table
      categories  the choosable categories
      back        the address to come back to afterwards
--}}
<form class="bulk-bar" id="{{ $id }}" method="post" action="{{ route('spending.categorize') }}" novalidate>
    @csrf
    <input type="hidden" name="back" value="{{ $back }}">
    <strong data-bulk-count data-bulk-none="Tick transactions to sort them">Tick transactions to sort them</strong>
    <div class="bulk-field">
        <label for="{{ $id }}-category">Set category</label>
        <select id="{{ $id }}-category" name="category">
            <option value="">Choose a category</option>
            @include('partials.category-options', ['categories' => $categories, 'selected' => old('category')])
        </select>
    </div>
    <button type="submit" class="button secondary" data-bulk-apply data-bulk-none="Apply to the ticked ones" @error('picked') aria-describedby="{{ $id }}-picked-error" @enderror>Apply to the ticked ones</button>
    <a href="{{ $back }}">Clear selection</a>
    @error('picked')
        <p class="error" id="{{ $id }}-picked-error">{{ $message }}</p>
    @enderror
</form>
