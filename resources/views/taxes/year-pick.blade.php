{{--
    The tax year picker on the Taxes pages (Keep 0.6, plan section J): the years with a
    tagged item, a payment, a target or a hand-typed item, and this year.
      route  the page's route name; years, year; id  the select's id; keep  more query values
--}}
<form class="filters year-pick" method="get" action="{{ route($route) }}" novalidate>
    @foreach ($keep ?? [] as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    <div class="field">
        <label for="{{ $id }}">Tax year</label>
        <select id="{{ $id }}" name="year">
            @foreach ($years as $choice)
                <option value="{{ $choice }}" @selected($choice === $year)>{{ $choice }}</option>
            @endforeach
        </select>
    </div>
    <div class="filter-actions"><button type="submit" class="button secondary">Show</button></div>
</form>
