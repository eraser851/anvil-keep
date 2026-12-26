@use('App\Support\Show')

{{--
    The holdings table (Keep 0.5, plan step 11, mockups YM1 to YM6), on Holdings and on
    Gains › Unrealized: each account as a group with its kind, cash and account value, each
    holding with its quantity, price and the price's day, value, basis, gain and percent,
    the account's subtotal, and every account's total when more than one is shown.
      on     Holdings::on(); checks  [account id => PositionsChecks::check()] (may be empty)
      capId  the caption's id; caption  its words
    Each holding's symbol links to its own page (the plan's "A holding").
    The quantity column reserves room for the longest decimals this table shows (6, 8 or 18
    places), not always for 18, so a holding's name has the width that is left.
--}}
@php
    $day = fn (string $d): string => substr($d, 0, 4) === substr($on['date'], 0, 4) ? Show::monthDay($d) : Show::shortDay($d);
    $pct = fn (?string $p) => $p === null ? new \Illuminate\Support\HtmlString('<span class="muted">—</span>') : new \Illuminate\Support\HtmlString('<span class="pct">'.e($p).'%</span>');
    $places = 0;
    foreach ($on['accounts'] as $row) {
        foreach ($row['holdings'] as $h) {
            $text = $h['value']->quantity->toPlainString();
            $places = max($places, str_contains($text, '.') ? strlen($text) - strpos($text, '.') - 1 : 0);
        }
    }
    $room = match (true) { $places > 8 => 'qf-18', $places > 6 => 'qf-8', default => 'qf-6' };
    $missingIn = fn (array $row): array => array_values(array_map(fn ($h) => $h['symbol'], array_filter($row['holdings'], fn ($h) => $h['value']->basisOpen === null)));
@endphp
<div class="table-wrap" role="region" aria-labelledby="{{ $capId }}" tabindex="0">
    <table class="hold-table two-line {{ $room }}">
        <caption id="{{ $capId }}" class="visually-hidden">{{ $caption }}</caption>
        <thead><tr><th scope="col">Holding</th><th scope="col" class="numeric">Quantity</th><th scope="col" class="numeric">Price, and its date</th><th scope="col" class="numeric">Value on {{ $day($on['date']) }}</th><th scope="col" class="numeric">Basis</th><th scope="col" class="numeric">Gain or loss (− for a loss)</th><th scope="col" class="numeric">Percent</th></tr></thead>
        <tbody>
            @foreach ($on['accounts'] as $row)
                @php
                    $a = $row['account'];
                    $check = $checks[$a->id] ?? null;
                    $differs = $check === null || $check['date'] !== $on['date'] ? [] : collect($check['differences'])->keyBy('security_id')->all();
                    $missing = $missingIn($row);
                @endphp
                <tr class="group-row"><th scope="rowgroup" colspan="7">{{ $a->name }}<span class="label-note">{{ $a->kind->label() }}{{ $a->tax_advantaged ? ', tax-advantaged' : '' }}, cash {{ $row['cash']->format() }}, account value {{ $row['account_value']->format() }}</span></th></tr>
                @forelse ($row['holdings'] as $h)
                    @php $v = $h['value']; $flag = $v->label !== null || $v->basisOpen === null || $v->oldPrice || isset($differs[$h['security_id']]); @endphp
                    <tr @class(['is-flagged' => $flag])>
                        <th scope="row"><a class="sym" href="{{ route('plan.investments.holding', [$a, $h['security_id'], 'date' => $on['date']]) }}">{{ $h['symbol'] }}<span class="visually-hidden"> in {{ $a->name }}: its lots, value over time and activity</span></a><span class="sec-name">{{ $h['name'] }}@if ($h['retired']), retired @endif</span>@if (isset($differs[$h['security_id']]))<span class="label-note"><span class="flag-mark chip warn">The positions file says {{ $differs[$h['security_id']]['file'] ?? 'none' }}</span></span>@endif</th>
                        <td class="numeric" data-label="Quantity">{{ Show::quantity($v->quantity) }}</td>
                        @if ($v->price === null)
                            <td class="numeric" data-label="Price"><span class="muted">No price</span><span class="label-note">At cost: never priced</span></td>
                            <td class="numeric lead-cell main-amount" data-label="Value"><span class="amount">{{ $v->value->format() }}</span><span class="label-note">At cost</span></td>
                        @else
                            <td class="numeric" data-label="Price"><span class="price">{{ $v->price->format() }}</span><span class="label-note">@if ($v->oldPrice)<span class="flag-mark chip warn">Price from {{ $day($v->priceDate) }}</span>@else{{ 'On '.$day($v->priceDate) }}@endif</span></td>
                            <td class="numeric lead-cell main-amount" data-label="Value"><span class="amount">{{ $v->value->format() }}</span></td>
                        @endif
                        @if ($v->basisOpen === null)
                            <td class="numeric" data-label="Basis"><span class="flag-mark chip warn">Basis missing</span></td>
                            <td class="numeric" data-label="Gain or loss"><span class="muted">Not worked out</span></td>
                            <td class="numeric" data-label="Percent"><span class="muted">—</span></td>
                        @else
                            <td class="numeric" data-label="Basis"><span class="amount">{{ $v->basisOpen->format() }}</span></td>
                            <td class="numeric" data-label="Gain or loss"><span class="amount">{{ $v->gain->formatSigned() }}</span></td>
                            <td class="numeric" data-label="Percent">{{ $pct($v->gainPercent) }}</td>
                        @endif
                    </tr>
                @empty
                    <tr><th scope="row"><span class="muted">Nothing held on {{ Show::shortDay($on['date']) }}</span></th><td></td><td></td><td class="numeric lead-cell main-amount" data-label="Value"><span class="amount">$0.00</span></td><td></td><td></td><td></td></tr>
                @endforelse
                @if ($row['holdings'] !== [])
                    <tr class="subtotal-row">
                        <th scope="row">Holdings in {{ $a->name }}@if ($missing !== [])<span class="label-note">{{ Show::list($missing) }}: basis missing, left out of the basis and gain</span>@endif</th>
                        <td></td><td></td>
                        <td class="numeric lead-cell main-amount" data-label="Value"><span class="amount">{{ $row['value']->format() }}</span></td>
                        <td class="numeric" data-label="Basis"><span class="amount">{{ $row['total']->basisOpen->format() }}</span></td>
                        <td class="numeric" data-label="Gain or loss"><span class="amount">{{ $row['total']->gain->formatSigned() }}</span></td>
                        <td class="numeric" data-label="Percent">{{ $pct($row['total']->gainPercent) }}</td>
                    </tr>
                @endif
            @endforeach
        </tbody>
        @if (count($on['accounts']) > 1)
            <tfoot>
                <tr class="total-row">
                    <th scope="row">All investment accounts' holdings</th>
                    <td></td><td></td>
                    <td class="numeric lead-cell main-amount" data-label="Value"><span class="amount">{{ $on['value']->format() }}</span></td>
                    <td class="numeric" data-label="Basis"><span class="amount">{{ $on['total']->basisOpen->format() }}</span></td>
                    <td class="numeric" data-label="Gain or loss"><span class="amount">{{ $on['total']->gain->formatSigned() }}</span></td>
                    <td class="numeric" data-label="Percent">{{ $pct($on['total']->gainPercent) }}</td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>
