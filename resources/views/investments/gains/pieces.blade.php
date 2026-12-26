@use('App\Support\Show')
@use('App\Invest\Term')

{{--
    Sale pieces as a table (Keep 0.5, plan section H, mockups YM35 and YM37): one row per lot a
    sale, a trade, cash in lieu or a network fee used.
      rows  Gains::pieces(); capId, caption; refs  each piece's reference in the tax package's
      gains.csv, by App\Taxes\PackageData::gainKey() (optional: Taxes › Gains, Keep 0.6)
--}}
<div class="table-wrap" role="region" aria-labelledby="{{ $capId }}" tabindex="0">
    <table class="piece-table two-line qf-18">
        <caption id="{{ $capId }}" class="visually-hidden">{{ $caption }}</caption>
        <thead><tr>@isset($refs)<th scope="col">Reference</th>@endisset<th scope="col">Security and account</th><th scope="col" class="numeric">Quantity</th><th scope="col">Acquired</th><th scope="col">Sold</th><th scope="col" class="numeric">Net proceeds</th><th scope="col" class="numeric">Basis</th><th scope="col" class="numeric">Gain or loss (− for a loss)</th><th scope="col">Term</th></tr></thead>
        <tbody>
            @foreach ($rows as $r)
                @php $p = $r['piece']; @endphp
                <tr @class(['is-flagged' => $r['basis_missing']]) @if ($p->basis !== null) data-gain-minor="{{ $p->gain()->minor() }}" @endif>
                    @isset($refs)<td data-label="Reference" class="ref">{{ $refs[App\Taxes\PackageData::gainKey($p)] ?? '' }}</td>@endisset
                    <th scope="row"><span class="sym">{{ $r['symbol'] }}</span><span class="sec-name">{{ $r['account']->name }}</span>@if ($r['note'] !== null)<span class="label-note">{{ $r['note'] }}</span>@endif @if ($r['basis_missing'])<span class="label-note">Basis missing: left out of the summary's totals, counted</span>@endif @if ($r['tax_advantaged'])<span class="label-note">Tax-advantaged: left out of the summary</span>@endif</th>
                    <td class="numeric" data-label="Quantity">{{ Show::quantity($p->quantity) }}</td>
                    <td data-label="Acquired"><time datetime="{{ $p->acquiredOn }}">{{ Show::shortDay($p->acquiredOn) }}</time></td>
                    <td data-label="Sold"><time datetime="{{ $p->soldOn }}">{{ Show::shortDay($p->soldOn) }}</time></td>
                    <td class="numeric" data-label="Net proceeds"><span class="amount">{{ $p->proceeds->format() }}</span></td>
                    @if ($p->basis === null)
                        <td class="numeric" data-label="Basis"><span class="flag-mark chip warn">Basis missing</span></td>
                        <td class="numeric lead-cell main-amount" data-label="Gain or loss"><span class="muted">Basis missing</span></td>
                    @else
                        <td class="numeric" data-label="Basis"><span class="amount">{{ $p->basis->format() }}</span></td>
                        <td class="numeric lead-cell main-amount" data-label="Gain or loss"><span class="amount">{{ $p->gain()->formatSigned() }}</span></td>
                    @endif
                    <td data-label="Term"><span class="term">{{ $p->term === Term::Long ? 'Long' : 'Short' }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
