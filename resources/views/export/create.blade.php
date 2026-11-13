{{--
    Export (Keep 0.3, W7; mockups export and export-file): what to export (the list as
    filtered, every transaction, budgets by month, categories), split transactions by
    line or by transaction, and the first lines of the file as a spreadsheet would read
    them. The form asks for the file; no script is needed.
--}}
@extends('anvil-ui::layouts.app')

@section('title', 'Export transactions')
@section('heading', 'Export transactions')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Export' => null]" />
@endsection

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        <div class="page-grid">
            <section class="panel" aria-labelledby="export-title">
                <div class="panel-heading"><div><p class="eyebrow">Export</p><h2 id="export-title">What to export</h2></div></div>
                <form class="stack-lg" method="get" action="{{ route('spending.export.file') }}" novalidate>
                    @foreach ($filters as $name => $value)
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endforeach

                    <fieldset class="choice-list">
                        <legend>What to export</legend>
                        <label><input type="radio" name="what" value="list" checked><strong>Transactions shown in the list</strong><span class="muted">{{ $listWords }}: {{ App\Support\Show::count($listCount, 'transaction') }}, a transfer counted in each of its accounts.</span></label>
                        <label><input type="radio" name="what" value="all"><strong>Every transaction</strong><span class="muted">All accounts{{ $first === null ? '' : ', from the first transaction ('.App\Support\Show::day($first).')' }}: {{ App\Support\Show::count($allCount, 'transaction') }}.</span></label>
                        <label><input type="radio" name="what" value="budgets"><strong>Budgets by month</strong><span class="muted">One row per category and month: budgeted, carried in, spent, left.</span></label>
                        <label><input type="radio" name="what" value="categories"><strong>Categories</strong><span class="muted">Group, name, money in or out, rolls over, retired.</span></label>
                    </fieldset>

                    <fieldset class="choice-list">
                        <legend>Split transactions</legend>
                        <label><input type="radio" name="split" value="lines" checked><strong>One row per split line</strong><span class="muted">Each line carries the transaction's id and its line number, so the lines can be put back together.</span></label>
                        <label><input type="radio" name="split" value="transactions"><strong>One row per transaction</strong><span class="muted">The category says “Split”.</span></label>
                    </fieldset>

                    <div class="form-actions">
                        <button type="submit" class="button primary">Export as CSV</button>
                        <a href="{{ route('spending', $filters) }}">Cancel</a>
                    </div>
                </form>
                <p class="muted small">The file opens in any spreadsheet. A cell that starts with =, +, − or @ is written with an apostrophe in front, so a spreadsheet shows it as text and never runs it.</p>
            </section>

            <section class="panel stack" aria-labelledby="file-title">
                <div class="panel-heading"><div><p class="eyebrow">What the file holds</p><h2 id="file-title">The first lines of the list's file</h2></div></div>
                <p class="muted small">UTF-8, comma-separated, a plain decimal amount with a minus for money out. Transaction ids are Keep's own; a split's lines share one.</p>
                <pre class="csv-preview" tabindex="0" aria-label="The header and the first rows of the file, as text">@foreach ($preview as $line){{ $line }}
@endforeach</pre>
            </section>
        </div>
    </div>
@endsection
