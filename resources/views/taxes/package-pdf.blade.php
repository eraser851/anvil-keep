{{--
    The package's PDF (Keep 0.6, plan section F, Z15, Z21; mockup package-pdf), made by
    App\Taxes\PackageMaker with the shared PdfRenderer: a first page with what is in the package,
    then one page per section ticked. Every figure carries the references of the CSV rows whose
    amount adds up to it. No link, font or picture from outside the app; styles in
    resources/pdf/package.css.
      year, sections, data (PackageData::year), household, madeOn, by, pages (the total, counted by a
      first pass; 0 in that pass), disclaimer, signRule
    The tables keep their captions in the HTML, but the PDF shows none (package.css): dompdf makes
    no tagged PDF, so a caption would only print the heading's words a second time.
--}}
@use('App\Money\Money')
@use('App\Support\Show')
@use('App\Taxes\PackageData')
@php
    $money = static fn (int $minor): string => Money::ofMinor($minor)->format();
    $order = array_values($sections);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>The package, tax year {{ $year }}</title>
</head>
<body>
<div class="running"><span class="right">Made {{ $madeOn }} · page <span class="page"></span> of {{ $pages }}</span>{{ $household !== '' ? $household.' · ' : '' }}tax year {{ $year }}</div>
<div class="closing">{{ $disclaimer }}</div>

<section class="page{{ $order === [] ? ' last' : '' }}">
    <h1>The package</h1>
    <p>{{ $household !== '' ? $household.', tax year '.$year : 'Tax year '.$year }}. Made in Anvil Keep on {{ $madeOn }}{{ $by ? ' by '.$by : '' }}.</p>
    <p class="disclaimer">{{ $disclaimer }}</p>
    <h2>What is in it</h2>
    <table>
        <caption>The files in the package</caption>
        <thead><tr><th>File</th><th>What it lists</th><th>References</th><th class="numeric">Rows</th></tr></thead>
        <tbody>
            @foreach ($order as $section)
                <tr><td class="file">{{ PackageData::SECTIONS[$section]['file'] }}</td><td>{{ PackageData::SECTIONS[$section]['title'] }}</td><td>{{ PackageData::SECTIONS[$section]['refs'] }}</td><td class="numeric">{{ number_format(count($data[$section]['rows'])) }}</td></tr>
            @endforeach
            <tr><td class="file">manifest.json</td><td>Each file's name, size and SHA-256, Keep's version and the date made</td><td></td><td></td></tr>
        </tbody>
    </table>
    <p>Every total in this summary is the exact sum of the amount of the CSV rows whose references it names. Amounts are in US dollars. {{ $signRule }}</p>
</section>

@foreach ($order as $i => $section)
    @php($s = $data[$section]['summary'])
    <section class="page{{ $i === count($order) - 1 ? ' last' : '' }}" data-section="{{ $section }}">
        @if ($section === 'tags')
            <h2>Tags by purpose</h2>
            <p>Every item you tagged that counts in {{ $year }}, by tag.</p>
            @if ($s['by_tag'] === [])
                <p>No tagged item counts in {{ $year }}.</p>
            @else
                <table>
                    <caption>Tags by purpose</caption>
                    <thead><tr><th>Tag</th><th>Purpose</th><th class="numeric">Items</th><th class="numeric">Total</th><th>Rows in tags.csv</th></tr></thead>
                    <tbody>
                        @foreach ($s['by_tag'] as $row)
                            <tr data-total="{{ $row['total']->minor() }}" data-refs="{{ $row['refs'] }}"><td>{{ $row['tag'] }}</td><td>{{ $row['purpose'] }}</td><td class="numeric">{{ number_format($row['count']) }}</td><td class="numeric">{{ $row['total']->format() }}</td><td class="refs">{{ $row['refs'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            @if ($s['moved'] !== [])
                <h3>Moved into {{ $year }}</h3>
                <ul>
                    @foreach ($s['moved'] as $row)
                        <li>{{ $row['payee'] }}, {{ Show::shortDay($row['date']) }}, {{ $money($row['amount']) }}, {{ $row['tag'] }}: moved from {{ $row['moved_from'] }}.@if ($row['moved_reason']) “{{ $row['moved_reason'] }}”@endif {{ $row['ref'] }}</li>
                    @endforeach
                </ul>
            @endif
        @elseif ($section === 'charitable')
            <h2>Charitable giving</h2>
            @if ($data['charitable']['rows'] === [])
                <p>No gift counts in {{ $year }}.</p>
            @else
                <table>
                    <caption>Charitable giving</caption>
                    <thead><tr><th>Reference</th><th>Date</th><th>Recipient</th><th>Document</th><th class="numeric">Amount or value</th></tr></thead>
                    <tbody>
                        @foreach ($data['charitable']['rows'] as $row)
                            <tr>
                                <td class="ref">{{ $row['ref'] }}</td>
                                <td>{{ Show::shortDay($row['date']) }}</td>
                                @php($recipient = $row['payee'].($row['moved_from'] ? ' (moved from '.$row['moved_from'].')' : '').($row['gift_id'] !== null ? ': '.$row['description'].', the value you stated' : ''))
                                <td>{{ $recipient }}</td>
                                <td>{{ $row['documents'] === [] ? PackageData::MARK : implode('; ', $row['documents']) }}</td>
                                <td class="numeric">{{ $money($row['amount']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        @if ($s['money_refs'] !== '')
                            <tr data-total="{{ $s['money_given']->minor() }}" data-refs="{{ $s['money_refs'] }}"><th colspan="4">Money given, {{ $s['money_refs'] }}</th><td class="numeric">{{ $s['money_given']->format() }}</td></tr>
                        @endif
                        @if ($s['goods_refs'] !== '')
                            <tr data-total="{{ $s['not_in_money']->minor() }}" data-refs="{{ $s['goods_refs'] }}"><th colspan="4">Not in money, the value you stated, {{ $s['goods_refs'] }}</th><td class="numeric">{{ $s['not_in_money']->format() }}</td></tr>
                        @endif
                    </tfoot>
                </table>
            @endif
        @elseif ($section === 'medical')
            <h2>Medical</h2>
            @if ($data['medical']['rows'] === [])
                <p>No medical item counts in {{ $year }}.</p>
            @else
                <p>{{ Show::count(count($data['medical']['rows']), 'item') }}, {{ $s['refs'] }} in medical.csv. Refunds tagged Medical lower the total.</p>
                <table>
                    <caption>Medical by the account that paid</caption>
                    <thead><tr><th>Paid from</th><th class="numeric">Items</th><th class="numeric">Total</th><th>Rows in medical.csv</th></tr></thead>
                    <tbody>
                        @foreach ($s['by_account'] as $row)
                            <tr data-total="{{ $row['total']->minor() }}" data-refs="{{ $row['refs'] }}"><td>{{ $row['name'] }}</td><td class="numeric">{{ number_format($row['count']) }}</td><td class="numeric">{{ $row['total']->format() }}</td><td class="refs">{{ $row['refs'] }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr data-total="{{ $s['total']->minor() }}" data-refs="{{ $s['refs'] }}"><th>Total</th><td class="numeric">{{ number_format(count($data['medical']['rows'])) }}</td><td class="numeric">{{ $s['total']->format() }}</td><td class="refs">{{ $s['refs'] }}</td></tr></tfoot>
                </table>
                <h3>By payee</h3>
                <table>
                    <caption>Medical by payee</caption>
                    <thead><tr><th>Payee</th><th class="numeric">Items</th><th class="numeric">Total</th></tr></thead>
                    <tbody>
                        @foreach ($s['by_payee'] as $row)
                            <tr><td>{{ $row['name'] }}</td><td class="numeric">{{ number_format($row['count']) }}</td><td class="numeric">{{ $row['total']->format() }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @elseif ($section === 'payments')
            <h2>Payments and withholding</h2>
            @foreach ($s['payees'] as $payee)
                @continue($payee['rows'] === [] && $payee['target'] === null)
                <h3>{{ $payee['all_estimated'] ? 'Estimated payments, '.mb_strtolower($payee['paid_to']) : 'Payments, '.$payee['paid_to'] }}</h3>
                @if ($payee['rows'] !== [])
                    <table>
                        <caption>Payments for the tax year</caption>
                        <thead><tr><th>Reference</th><th>Period</th><th>Paid on</th><th>Paid from</th><th class="numeric">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($payee['rows'] as $row)
                                <tr><td class="ref">{{ $row['ref'] }}</td><td>{{ $row['period'] ?? $row['kind'] }}</td><td>{{ Show::shortDay($row['paid_on']) }}@if ($row['paid_on'] !== null && (int) substr($row['paid_on'], 0, 4) !== $year), for {{ $year }}@endif</td><td>{{ $row['account'] ?? 'Not linked' }}</td><td class="numeric">{{ $money($row['amount']) }}</td></tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr data-total="{{ $payee['total']->minor() }}" data-refs="{{ $payee['refs'] }}"><th colspan="4">For {{ $year }}, {{ $payee['refs'] }}</th><td class="numeric">{{ $payee['total']->format() }}</td></tr></tfoot>
                    </table>
                @endif
                @if ($payee['target'] !== null)
                    <p>Your target, as you typed it: {{ $money($payee['target']->amount_minor) }}@if ($payee['target']->note) (“{{ $payee['target']->note }}”)@endif. Paid less your target: {{ $payee['difference']->format() }}.</p>
                @endif
            @endforeach
            @if ($s['withholding'] !== [])
                <h3>Withholding, from tagged paycheck lines (Social Security, Medicare and other untagged lines are not in it)</h3>
                <table>
                    <caption>Withholding</caption>
                    <thead><tr><th>Withheld</th><th class="numeric">Lines</th><th class="numeric">Total</th><th>Rows in payments.csv</th></tr></thead>
                    <tbody>
                        @foreach ($s['withholding'] as $row)
                            <tr data-total="{{ $row['total']->minor() }}" data-refs="{{ $row['refs'] }}"><td>{{ $row['label'] }}</td><td class="numeric">{{ number_format($row['count']) }}</td><td class="numeric">{{ $row['total']->format() }}</td><td class="refs">{{ $row['refs'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            @if ($s['statements'] !== [])
                <h3>Typed from a statement, listed apart and in no total above</h3>
                <ul>
                    @foreach ($s['statements'] as $row)
                        <li>{{ $row['ref'] }} {{ $row['paid_to'] }}, {{ $row['kind'] }}@if ($row['period']), {{ $row['period'] }}@endif: {{ $money($row['amount']) }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($s['payees'] === [] && $s['withholding'] === [] && $s['statements'] === [])
                <p>No payment or withholding counts in {{ $year }}.</p>
            @endif
            <p>For reference: your wage and tax statements are the record.</p>
        @elseif ($section === 'gains')
            <h2>Gains</h2>
            <p>From the sales you recorded, by the date of the sale. Keep does not adjust for wash sales or other rules that can change a gain. Your broker's year-end form may differ.</p>
            @if ($data['gains']['rows'] === [])
                <p>No sale in {{ $year }}.</p>
            @else
                <table>
                    <caption>Gains by term</caption>
                    <thead><tr><th>Term</th><th class="numeric">Pieces</th><th class="numeric">Net proceeds</th><th class="numeric">Basis</th><th class="numeric">Gain or loss</th><th>Rows in gains.csv</th></tr></thead>
                    <tbody>
                        @foreach (['short' => 'Short term', 'long' => 'Long term'] as $term => $label)
                            <tr data-total="{{ $s[$term]['gain'] }}" data-refs="{{ $s[$term]['refs'] }}"><td>{{ $label }}</td><td class="numeric">{{ number_format($s[$term]['count']) }}</td><td class="numeric">{{ $money($s[$term]['proceeds']) }}</td><td class="numeric">{{ $money($s[$term]['basis']) }}</td><td class="numeric">{{ Money::ofMinor($s[$term]['gain'])->formatSigned() }}</td><td class="refs">{{ $s[$term]['refs'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($s['apart'] !== [])
                    <h3>Listed apart, in no total</h3>
                    <ul>
                        @foreach ($s['apart'] as $row)
                            <li>{{ $row['ref'] }} {{ $row['symbol'] }} in {{ $row['account'] }}, sold {{ Show::shortDay($row['sold']) }}, net proceeds {{ $money($row['proceeds']) }}: {{ mb_strtolower($row['left_out_because']) }}.</li>
                        @endforeach
                    </ul>
                @endif
                <p>{{ Show::count(count($data['gains']['rows']), 'row') }} in gains.csv.</p>
            @endif
        @elseif ($section === 'income')
            <h2>Money in by category</h2>
            <p>The same arithmetic as Spending, for the calendar year. For reference: your wage and tax statements are the record.</p>
            @if ($data['income']['rows'] === [])
                <p>No money in for {{ $year }}.</p>
            @else
                <table>
                    <caption>Money in by category</caption>
                    <thead><tr><th>Category</th><th class="numeric">Rows</th><th class="numeric">Total</th><th>Rows in income-by-category.csv</th></tr></thead>
                    <tbody>
                        @foreach ($s['by_category'] as $row)
                            <tr data-total="{{ $row['total']->minor() }}" data-refs="{{ $row['refs'] }}"><td>{{ $row['category'] }}</td><td class="numeric">{{ number_format($row['count']) }}</td><td class="numeric">{{ $row['total']->format() }}</td><td class="refs">{{ $row['refs'] }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr data-total="{{ $s['total']->minor() }}" data-refs="{{ $s['refs'] }}"><th>Total</th><td class="numeric">{{ number_format(count($data['income']['rows'])) }}</td><td class="numeric">{{ $s['total']->format() }}</td><td class="refs">{{ $s['refs'] }}</td></tr></tfoot>
                </table>
            @endif
        @endif
    </section>
@endforeach
</body>
</html>
