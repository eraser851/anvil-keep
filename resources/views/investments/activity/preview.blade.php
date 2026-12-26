{{--
    "What this makes" (Keep 0.5, mockups YM10 to YM25): ActivityPreview::run()'s cash rows,
    the lots made, a sale's pieces and the lots left, worked out as saving would; for a
    split, under its lots, what falls below the decimal places (mockup act-split.html).
      preview  ['cash' => [...], 'made' => [...], 'pieces' => [...], 'left' => [...], 'split' => [...]]
--}}
@use('App\Support\Show')
<div class="preview-part">
    <h3>Cash</h3>
    @forelse ($preview['cash'] as $row)
        <p><span class="amount">{{ $row['amount'] }}</span> {{ $row['out'] ? 'out of' : 'into' }} {{ $row['account'] }}'s cash on {{ $row['date'] }}: <q>{{ $row['payee'] }}</q>@if (! $row['trade_leg']), {{ $row['category'] ?? 'needs a category' }}@endif.</p>
    @empty
        <p>No cash: it moves no money.</p>
    @endforelse
    @if (collect($preview['cash'])->contains('trade_leg', true))
        <p class="leg-note">An investment leg is left out of Spending, the budget and Home's money in and out, as a transfer is.</p>
    @endif
</div>

@if ($preview['made'] !== [])
    <div class="preview-part">
        <h3>Lots</h3>
        @foreach ($preview['made'] as $lot)
            <p>A new lot of {{ Show::quantity($lot['quantity']) }} {{ $lot['symbol'] }} in {{ $lot['account'] }}, acquired {{ Show::shortDay($lot['acquired']) }}, basis {{ $lot['basis'] ?? 'unknown' }}.</p>
        @endforeach
    </div>
@endif

@if ($preview['pieces'] !== [])
    <div class="preview-part">
        <h3>Sale pieces</h3>
        <p>{{ count($preview['pieces']) === 1 ? 'One lot is used.' : count($preview['pieces']).' lots are used. Net proceeds are shared by quantity, the last piece taking the remainder.' }}</p>
        <div class="table-wrap" role="region" aria-labelledby="ps-cap" tabindex="0">
            <table class="piece-table two-line">
                <caption id="ps-cap" class="visually-hidden">The sale's pieces: one per lot used</caption>
                <thead><tr><th scope="col">From the lot acquired</th><th scope="col" class="numeric">Quantity</th><th scope="col" class="numeric">Net proceeds</th><th scope="col" class="numeric">Basis</th><th scope="col" class="numeric">Gain or loss (− for a loss)</th><th scope="col">Term</th></tr></thead>
                <tbody>
                    @foreach ($preview['pieces'] as $piece)
                        <tr>
                            <th scope="row"><time datetime="{{ $piece['acquired'] }}">{{ Show::shortDay($piece['acquired']) }}</time></th>
                            <td class="numeric" data-label="Quantity">{{ Show::quantity($piece['quantity']) }}</td>
                            <td class="numeric" data-label="Net proceeds"><span class="amount">{{ $piece['proceeds'] }}</span></td>
                            <td class="numeric" data-label="Basis">@if ($piece['basis'] !== null)<span class="amount">{{ $piece['basis'] }}</span>@else<span class="muted">Missing</span>@endif</td>
                            <td class="numeric lead-cell main-amount" data-label="Gain or loss">@if ($piece['gain'] !== null)<span class="amount">{{ $piece['gain'] }}</span>@else<span class="muted">Basis missing</span>@endif</td>
                            <td data-label="Term">{{ $piece['term'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif

@foreach ($preview['left'] as $i => $holding)
    <div class="preview-part">
        <h3>Lots left: {{ $holding['symbol'] }} in {{ $holding['account'] }}</h3>
        @if ($holding['lots'] === [])
            <p>None: nothing of it is held there after this.</p>
        @else
            <div class="table-wrap" role="region" aria-labelledby="pl-cap-{{ $i }}" tabindex="0">
                <table class="lot-table two-line">
                    <caption id="pl-cap-{{ $i }}" class="visually-hidden">{{ $holding['symbol'] }}'s open lots in {{ $holding['account'] }} after this</caption>
                    <thead><tr><th scope="col">Acquired</th><th scope="col" class="numeric">Quantity</th><th scope="col" class="numeric">Basis</th></tr></thead>
                    <tbody>
                        @foreach ($holding['lots'] as $lot)
                            <tr>
                                <th scope="row"><time datetime="{{ $lot['acquired'] }}">{{ Show::shortDay($lot['acquired']) }}</time></th>
                                <td class="numeric" data-label="Quantity">{{ Show::quantity($lot['quantity']) }}</td>
                                <td class="numeric lead-cell main-amount show-label" data-label="Basis">@if ($lot['basis'] !== null)<span class="amount">{{ $lot['basis'] }}</span>@else<span class="muted">Unknown</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if ($loop->last)
            @foreach ($preview['split'] ?? [] as $note)
                <p class="leg-note">{{ $note }}</p>
            @endforeach
        @endif
    </div>
@endforeach
