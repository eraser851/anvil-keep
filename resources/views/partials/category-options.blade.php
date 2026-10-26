{{--
    The categories a transaction can be given, in their groups (CategoryService::choosable()).
      categories  the choosable categories, in group order
      selected    the chosen category id, or null
      current     the category a transaction has now, shown even when it is retired (optional)
--}}
@php
    $selectedId = $selected === null || $selected === '' ? null : (int) $selected;
    $current = $current ?? null;
@endphp
@if ($current !== null && $current->isRetired())
    <optgroup label="Retired">
        <option value="{{ $current->id }}" @selected($selectedId === $current->id)>{{ $current->label() }} (retired)</option>
    </optgroup>
@endif
@foreach ($categories->groupBy(fn ($category) => $category->group->id) as $group)
    <optgroup label="{{ $group->first()->group->name }}">
        @foreach ($group as $category)
            <option value="{{ $category->id }}" @selected($selectedId === $category->id)>{{ $category->name }}</option>
        @endforeach
    </optgroup>
@endforeach
