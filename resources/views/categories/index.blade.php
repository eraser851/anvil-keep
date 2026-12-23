@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Categories\CategoryKind')

@section('title', 'Categories')
@section('eyebrow', 'Spending')
@section('heading', 'Categories')

@section('content')
    @include('partials.spending-tabs')

    @include('partials.status')

    <div class="page-grid">
        <div class="stack-lg">
            <section class="panel" aria-labelledby="cats-title">
                <div class="panel-heading"><div><p class="eyebrow">Starter set</p><h2 id="cats-title">Your categories</h2><p class="muted small">In groups, each money in or money out. Transfers between your accounts don't take a category.</p></div></div>
                @if ($groups->isEmpty())
                    <p class="empty-state"><strong>No categories yet</strong>{{ Gate::allows('change-household') ? 'Add one with the form beside this list.' : 'The categories show here once there are some.' }}</p>
                @endif
                <div class="group-list">
                    @foreach ($groups as $group)
                        @php
                            $active = $group->categories->filter(fn ($c) => ! $c->isRetired());
                            $kinds = $active->map(fn ($c) => $c->kind)->unique(fn ($k) => $k->value);
                            $groupKind = $kinds->count() === 1 ? $kinds->first() : null;
                        @endphp
                        @continue($active->isEmpty())
                        <section class="group" aria-labelledby="g-{{ $group->id }}">
                            <h3 id="g-{{ $group->id }}">{{ $group->name }}@if ($groupKind !== null) <span class="status neutral chip">{{ $groupKind->label() }}</span>@endif</h3>
                            <div class="cat-wrap">
                                <table class="stack-table cat-table quiet-head">
                                    <caption class="visually-hidden">{{ $group->name }}: its categories</caption>
                                    <colgroup><col class="c-name"><col class="c-used"><col class="c-act"></colgroup>
                                    <thead><tr><th scope="col">Category</th><th scope="col" class="numeric">Used on</th><th scope="col"><span class="visually-hidden">Change</span></th></tr></thead>
                                    <tbody>
                                        @foreach ($active as $category)
                                            @php $used = $usage[$category->id] ?? 0; @endphp
                                            <tr>
                                                <td><strong>{{ $category->name }}</strong>@if ($groupKind === null)<span class="meta">{{ $category->kind->label() }}</span>@endif @if ($category->suggestedTag !== null)<span class="meta">Suggests the tax tag {{ $category->suggestedTag->name }}</span>@endif</td>
                                                <td class="numeric" data-label="Used on">{{ $used === 0 ? 'Not used yet' : Show::count($used, 'transaction') }}</td>
                                                <td class="actions-cell">
                                                    @can('change-household')
                                                    <div class="row-actions">
                                                        <details class="inline-edit">
                                                            <summary class="button secondary small">Rename</summary>
                                                            <form class="inline-form" method="post" action="{{ route('categories.update', $category) }}" novalidate>
                                                                @csrf
                                                                @method('PUT')
                                                                <div class="field">
                                                                    <label for="rn-{{ $category->id }}">New name for {{ $category->name }}</label>
                                                                    <input id="rn-{{ $category->id }}" name="name" type="text" value="{{ $category->name }}" maxlength="100" autocomplete="off">
                                                                </div>
                                                                <div class="form-actions"><button type="submit" class="button secondary small">Save name</button></div>
                                                            </form>
                                                            @if ($hasTaxTags)
                                                                {{-- Keep 0.6 (mockup category-tag): the tag it suggests, on its own page with the preview of the past. --}}
                                                                <p><x-change-link :text="true" href="{{ route('categories.tag', $category) }}">Suggested tax tag: {{ $category->suggestedTag?->name ?? 'None' }}<span class="visually-hidden">, for {{ $category->name }}</span></x-change-link></p>
                                                            @endif
                                                        </details>
                                                        @if ($used === 0 && ! isset($budgeted[$category->id]))
                                                            <details class="inline-edit">
                                                                <summary class="button secondary small">Delete</summary>
                                                                <form class="inline-form" method="post" action="{{ route('categories.destroy', $category) }}" novalidate>
                                                                    @csrf
                                                                    @method('DELETE')
                                                                    <p>{{ $category->name }} has never been used, so it can be deleted.</p>
                                                                    <div class="form-actions"><button type="submit" class="button danger small">Delete {{ $category->name }}</button></div>
                                                                </form>
                                                            </details>
                                                        @else
                                                            <details class="inline-edit">
                                                                <summary class="button secondary small">Retire</summary>
                                                                <form class="inline-form" method="post" action="{{ route('categories.retire', $category) }}" novalidate>
                                                                    @csrf
                                                                    {{-- Keep 0.3 (mockup category-retire, WM26). --}}
                                                                    <p>{{ $category->name }} has {{ Show::list(array_values(array_filter([$used > 0 ? Show::count($used, 'transaction') : null, isset($budgeted[$category->id]) ? 'a budget' : null]))) }}, so it can't be deleted: that would change the months it is in.</p>
                                                                    <p>Retire it instead. It stays in every past month, in the reports and in the budget's history; it leaves the pickers and new months' budgets. It can be brought back.</p>
                                                                    <div class="form-actions"><button type="submit" class="button danger small">Retire {{ $category->name }}</button></div>
                                                                </form>
                                                            </details>
                                                        @endif
                                                    </div>
                                                    @endcan
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    @endforeach
                </div>
            </section>

            @if ($retired->isNotEmpty())
                <details class="disclosure">
                    <summary>Retired categories ({{ $retired->count() }})</summary>
                    <div class="table-wrap">
                        <table class="stack-table">
                            <caption class="visually-hidden">Retired categories</caption>
                            <thead><tr><th scope="col">Category</th><th scope="col">Retired on</th><th scope="col" class="numeric">Still on</th><th scope="col"><span class="visually-hidden">Bring back</span></th></tr></thead>
                            <tbody>
                                @foreach ($retired as $category)
                                    <tr>
                                        <td><strong>{{ $category->name }}</strong><span class="meta">{{ $category->group->name }}</span></td>
                                        <td data-label="Retired on">{{ Show::day($category->retired_at) }}</td>
                                        <td class="numeric" data-label="Still on">{{ Show::count($usage[$category->id] ?? 0, 'transaction') }}</td>
                                        <td class="actions-cell">
                                            @can('change-household')
                                            <div class="row-actions">
                                                <form method="post" action="{{ route('categories.restore', $category) }}">
                                                    @csrf
                                                    <button type="submit" class="button secondary small">Bring it back</button>
                                                </form>
                                            </div>
                                            @endcan
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
        </div>

        <div class="stack-lg">
            @can('change-household')
            <section class="panel" aria-labelledby="add-title">
                <div class="panel-heading"><div><p class="eyebrow">New</p><h2 id="add-title">Add a category</h2></div></div>
                <form class="stack" method="post" action="{{ route('categories.store') }}" novalidate>
                    @csrf
                    <x-anvil-ui::field name="name" label="Name" :value="$values['name']" placeholder="For example, Pet care" autocomplete="off" maxlength="100" required />
                    <div class="field">
                        <label for="c-group">Group</label>
                        <select id="c-group" name="group">
                            @foreach ($groups as $group)
                                <option value="{{ $group->id }}" @selected($values['group'] === (string) $group->id)>{{ $group->name }}</option>
                            @endforeach
                            <option value="new" @selected($values['group'] === 'new')>A new group</option>
                        </select>
                    </div>
                    <x-anvil-ui::field name="new_group" label="The new group's name" :optional="true" :value="$values['new_group']" autocomplete="off" maxlength="100" help="Only when you choose A new group." />
                    <fieldset class="stack-sm">
                        <legend>Kind</legend>
                        <div class="choice-row">
                            <label class="choice"><input type="radio" name="kind" value="{{ CategoryKind::Out->value }}" @checked($values['kind'] === CategoryKind::Out->value)><span>Money out</span></label>
                            <label class="choice"><input type="radio" name="kind" value="{{ CategoryKind::In->value }}" @checked($values['kind'] === CategoryKind::In->value)><span>Money in</span></label>
                        </div>
                    </fieldset>
                    <div class="form-actions"><button type="submit" class="button primary">Add category</button></div>
                </form>
            </section>
            @endcan

            @can('change-household')
            <section class="panel" aria-labelledby="about-title">
                <div class="panel-heading"><div><p class="eyebrow">How they work</p><h2 id="about-title">Retire, rename, delete</h2></div></div>
                <ul class="stack-sm">
                    <li><strong>Rename</strong> changes the name everywhere, on old transactions too.</li>
                    <li><strong>Retire</strong> a category you no longer use. It stays on old transactions and in past months' totals; you just can't choose it for new ones.</li>
                    <li><strong>Delete</strong> is offered only for a category that has never been used.</li>
                </ul>
            </section>
            @endcan
        </div>
    </div>
@endsection
