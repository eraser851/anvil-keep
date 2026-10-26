{{--
    The CSV columns saved for an account, in words (mockup question KM8).
      columns  App\Imports\Csv\CsvColumns, or null
      savedAt  when they were saved, or null
--}}
@use('App\Support\Show')
@use('App\Imports\Csv\CsvColumns')
@if ($columns === null)
    None saved yet.
@else
    @php
        $parts = ['date from '.$columns->date.' ('.$columns->dateFormat->value.')', 'payee from '.$columns->payee];
        if ($columns->amountStyle === CsvColumns::TWO) {
            $parts[] = 'money out from '.$columns->out;
            $parts[] = 'money in from '.$columns->in;
        } else {
            $parts[] = 'amount from '.$columns->amount.($columns->amountStyle === CsvColumns::MINUS_IN ? ' (a minus sign means money in)' : '');
        }
        if ($columns->memo !== null) {
            $parts[] = 'memo from '.$columns->memo;
        }
    @endphp
    Saved {{ $savedAt === null ? '' : Show::relativeDay($savedAt) }}: {{ implode(', ', $parts) }}
@endif
