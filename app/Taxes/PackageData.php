<?php

namespace App\Taxes;

use App\Invest\Gains;
use App\Invest\Term;
use App\Models\Account;
use App\Models\Category;
use App\Models\TaxDocument;
use App\Models\TaxDocumentLink;
use App\Models\TaxManualItem;
use App\Models\TaxPayment;
use App\Models\TaxTag;
use App\Models\Transaction;
use App\Money\Money;

/**
 * What a tax year's package holds (Keep 0.6, plan section F, Z14, Z21): the
 * rows of each CSV, each with its reference (MED-3, CHR-1, GNS-2 and so on),
 * the ids of the transaction, split line or hand-typed record it came from,
 * and `amount` by the Taxes sign rule beside `recorded_amount` as Keep
 * stores it; and the figures of the PDF, each the sum of the `amount` of the
 * rows its references name.
 *
 * The same references are shown on the Medical, Charitable giving and Gains
 * lists, so a figure on a screen, a line of the PDF and a row of a CSV can be
 * matched by eye. They are numbered afresh each time from the year's rows in
 * the order the lists show them; "key" is what stays the same for a row from
 * one package to the next (it is what "Changed since the package of ..."
 * compares).
 *
 * Every figure comes from the same services as the Taxes tabs (TagTotals,
 * PurposeItems, PaymentsYear, Gains, IncomeByCategory): the package adds no
 * arithmetic of its own beyond adding its rows.
 */
final class PackageData
{
    /** The sections in their order, with their CSV file and what each lists (mockup package). */
    public const SECTIONS = [
        'tags' => ['file' => 'tags.csv', 'title' => 'Tags by purpose', 'refs' => 'TAG'],
        'charitable' => ['file' => 'charitable.csv', 'title' => 'Charitable giving', 'refs' => 'CHR (money given) and CHV (not in money, the value you stated)'],
        'medical' => ['file' => 'medical.csv', 'title' => 'Medical', 'refs' => 'MED'],
        'payments' => ['file' => 'payments.csv', 'title' => 'Payments and withholding', 'refs' => 'PAY (estimated payments) and WHF, WHS (withholding: federal, state)'],
        'gains' => ['file' => 'gains.csv', 'title' => 'Gains', 'refs' => 'GNS (short term), GNL (long term), GNX (left out: basis missing or tax-advantaged)'],
        'income' => ['file' => 'income-by-category.csv', 'title' => 'Money in by category', 'refs' => 'INC'],
    ];

    public const MARK = 'No document in the vault';

    public function __construct(
        private readonly TagTotals $totals,
        private readonly PurposeItems $purposes,
        private readonly PaymentsYear $payments,
        private readonly Gains $gains,
        private readonly IncomeByCategory $income,
    ) {}

    /**
     * Every section of a year: its rows (each with ref, key and its columns)
     * and what the PDF shows of it.
     *
     * @return array<string, array{rows: list<array<string, mixed>>, summary: array<string, mixed>}>
     *
     * Worked out afresh on each call (nothing is kept between requests).
     */
    public function year(int $year): array
    {
        $accounts = Account::query()->pluck('name', 'id');
        $categories = Category::query()->with('group')->get()->keyBy('id');
        $tags = TaxTag::query()->orderBy('position')->orderBy('id')->get()->keyBy('id');
        $bank = Transaction::query()->whereIn('id', $this->totals->items($year)->pluck('transaction_id')->unique()->all())->pluck('bank_text', 'id');

        $tagged = function (object $item, string $ref) use ($accounts, $categories, $tags, $bank): array {
            $tag = $tags[$item->tax_tag_id] ?? null;

            return [
                'ref' => $ref,
                'key' => $item->transaction_id.'|'.($item->line_id ?? '-').'|'.$item->tax_tag_id,
                'transaction_id' => $item->transaction_id,
                'split_line_id' => $item->line_id,
                'line' => $item->line,
                'date' => $item->date,
                'tax_year' => $item->tax_year,
                'moved_from' => $item->moved_from,
                'moved_reason' => $item->moved_reason,
                'account' => (string) ($accounts[$item->account_id] ?? ''),
                'payee' => $item->payee,
                'bank_text' => $bank[$item->transaction_id] ?? null,
                'category' => $item->category === null ? 'No category' : ($categories[$item->category]?->label() ?? ''),
                'line_memo' => $item->line_memo,
                'tag' => $tag?->name,
                'purpose' => $tag?->purpose->label(),
                'set_by' => $item->set_by,
                'rule_id' => $item->rule_id,
                'amount' => -$item->amount_minor,
                'recorded_amount' => $item->amount_minor,
            ];
        };

        // Tags by purpose: one row per tag on an item, in the list's order.
        $tagRows = [];
        $byTag = [];

        foreach ($this->totals->items($year) as $item) {
            $row = $tagged($item, 'TAG-'.(count($tagRows) + 1));
            $tagRows[] = $row;
            $byTag[$item->tax_tag_id][] = $row;
        }

        $tagSummary = [];

        foreach ($tags as $tag) {
            $mine = $byTag[$tag->id] ?? [];

            if ($mine !== []) {
                $tagSummary[] = ['tag' => $tag->name, 'purpose' => $tag->purpose->label(), 'count' => count($mine), 'total' => self::sum($mine), 'refs' => self::span(array_column($mine, 'ref'))];
            }
        }

        $moved = array_values(array_filter($tagRows, static fn (array $r): bool => $r['moved_from'] !== null));

        // Medical: each item once (PurposeItems), by date.
        $medicalItems = $this->purposes->items($year, TagPurpose::Medical);
        $medicalRows = [];

        foreach ($medicalItems as $i => $item) {
            $row = $tagged($item, 'MED-'.($i + 1));
            $row['key'] = $item->transaction_id.'|'.($item->line_id ?? '-');
            $row['tag'] = implode('; ', $item->tags);
            $medicalRows[] = $row;
        }

        $byAccount = [];
        $byPayee = [];

        foreach ($medicalRows as $row) {
            $byAccount[$row['account']][] = $row;
            $byPayee[$row['payee']][] = $row;
        }

        uksort($byAccount, static fn ($a, $b): int => strnatcasecmp((string) $a, (string) $b));
        uksort($byPayee, static fn ($a, $b): int => strnatcasecmp((string) $a, (string) $b));

        // Charitable: money given (CHR), then gifts not in money (CHV).
        $charitable = $this->purposes->charitable($year);
        $documents = $this->documentsFor($year);
        $charitableRows = [];

        foreach ($charitable['money'] as $i => $item) {
            $row = $tagged($item, 'CHR-'.($i + 1));
            $row['key'] = 'money|'.$item->transaction_id.'|'.($item->line_id ?? '-');
            $row['tag'] = implode('; ', $item->tags);
            $ids = array_values(array_unique([...($documents['lines'][$item->line_id ?? 0] ?? []), ...($item->line_id === null ? ($documents['transactions'][$item->transaction_id] ?? []) : [])]));
            $row = [...$row, 'gift_id' => null, 'description' => null, 'documents' => array_map(static fn (int $id): string => $documents['by_id'][$id], $ids), 'document_ids' => $ids, 'mark' => $ids === [] ? self::MARK : null];
            $charitableRows[] = $row;
        }

        $money = $charitableRows;

        foreach ($charitable['goods'] as $i => $gift) {
            $title = $gift->tax_document_id !== null ? ($documents['by_id'][$gift->tax_document_id] ?? null) : null;
            $charitableRows[] = [
                'ref' => 'CHV-'.($i + 1),
                'key' => 'goods|'.$gift->id,
                'transaction_id' => null, 'split_line_id' => null, 'line' => null,
                'gift_id' => $gift->id,
                'date' => $gift->date->format('Y-m-d'),
                'tax_year' => $gift->tax_year,
                'moved_from' => null, 'moved_reason' => null,
                'account' => null,
                'payee' => $gift->recipient,
                'bank_text' => null, 'category' => null, 'line_memo' => null,
                'tag' => $gift->tag?->name,
                'purpose' => $gift->tag?->purpose->label(),
                'set_by' => 'you', 'rule_id' => null,
                'description' => $gift->description,
                'documents' => $title === null ? [] : [$title],
                'document_ids' => $title === null ? [] : [(int) $gift->tax_document_id],
                'mark' => $title === null ? self::MARK : null,
                'amount' => $gift->amount_minor,
                'recorded_amount' => null,
            ];
        }

        $goods = array_values(array_filter($charitableRows, static fn (array $r): bool => $r['gift_id'] !== null));

        // Payments: recorded payments for the year (PAY), then withholding from tagged lines by tag (WHF, WHS, WHO), then figures from statements (STM).
        $paymentRows = [];
        $payees = [];

        foreach ($this->payments->byPayee($year) as $group) {
            $mine = [];

            foreach ($group['rows'] as $payment) {
                if ($payment->isWaiting()) {
                    continue;
                }

                $row = self::paymentRow($payment, 'PAY-'.(count(array_filter($paymentRows, static fn (array $r): bool => str_starts_with($r['ref'], 'PAY-'))) + 1));
                $paymentRows[] = $row;
                $mine[] = $row;
            }

            $payees[] = ['paid_to' => $group['paid_to'], 'all_estimated' => $group['all_estimated'], 'rows' => $mine, 'total' => self::sum($mine), 'refs' => self::span(array_column($mine, 'ref')), 'target' => $group['target'], 'difference' => $group['difference']];
        }

        $withholding = $this->payments->withholding($year);
        $withheld = [];
        $prefixes = [];

        foreach ($withholding['by_tag'] as $entry) {
            $prefixes[$entry['tag']->id] = self::withholdingPrefix($entry['tag'], $prefixes);
        }

        foreach ($withholding['items'] as $item) {
            $prefix = $prefixes[$item->tax_tag_id];
            $n = count($withheld[$item->tax_tag_id] ?? []) + 1;
            $row = $tagged($item, $prefix.'-'.$n);
            $row = ['kind_of_row' => 'withholding', 'payment_id' => null, 'paid_to' => null, 'kind' => null, 'period' => null, 'due_on' => null, 'paid_on' => null, ...$row];
            $withheld[$item->tax_tag_id][] = $row;
        }

        $withholdingSummary = [];

        foreach ($withholding['by_tag'] as $entry) {
            $mine = $withheld[$entry['tag']->id] ?? [];
            array_push($paymentRows, ...$mine);
            $withholdingSummary[] = ['tag' => $entry['tag']->name, 'label' => self::withheldLabel($entry['tag']->name), 'count' => count($mine), 'total' => self::sum($mine), 'refs' => self::span(array_column($mine, 'ref'))];
        }

        $statements = [];

        foreach ($this->payments->fromStatements($year)['rows'] as $i => $payment) {
            $row = self::paymentRow($payment, 'STM-'.($i + 1));
            $row['kind_of_row'] = 'from a statement';
            $statements[] = $row;
            $paymentRows[] = $row;
        }

        // Gains: short term (GNS), long term (GNL), then those left out (GNX), each by the date of the sale.
        $summary = $this->gains->summary((string) $year);
        $bySold = static function (array $rows): array {
            usort($rows, static fn (array $a, array $b): int => [$a['piece']->soldOn] <=> [$b['piece']->soldOn]);

            return $rows;
        };
        $short = $bySold(array_values(array_filter($summary['counted'], static fn (array $r): bool => $r['piece']->term === Term::Short)));
        $long = $bySold(array_values(array_filter($summary['counted'], static fn (array $r): bool => $r['piece']->term === Term::Long)));
        $apart = $bySold([...$summary['basis_missing'], ...$summary['tax_advantaged']]);
        $gainRows = [];

        foreach ([['GNS', $short], ['GNL', $long], ['GNX', $apart]] as [$prefix, $rows]) {
            foreach ($rows as $i => $r) {
                $gainRows[] = self::gainRow($r, $prefix.'-'.($i + 1), $prefix === 'GNX');
            }
        }

        $gainsOf = static fn (string $prefix): array => array_values(array_filter($gainRows, static fn (array $r): bool => str_starts_with($r['ref'], $prefix.'-')));
        $termSummary = static function (array $rows): array {
            return [
                'count' => count($rows),
                'proceeds' => array_sum(array_column($rows, 'proceeds')),
                'basis' => array_sum(array_column($rows, 'basis')),
                'gain' => array_sum(array_column($rows, 'gain')),
                'refs' => self::span(array_column($rows, 'ref')),
            ];
        };

        // Money in by category, as Spending: by category, each by date.
        $incomeRows = [];
        $incomeSummary = [];
        $incomeYear = $this->income->year($year);
        $incomeAccounts = $accounts;

        foreach ($incomeYear['groups'] as $group) {
            $mine = [];

            foreach ($group['rows'] as $r) {
                $row = [
                    'ref' => 'INC-'.(count($incomeRows) + 1),
                    'key' => $r->transaction_id.'|'.($r->line_id ?? '-'),
                    'transaction_id' => $r->transaction_id,
                    'split_line_id' => $r->line_id,
                    'line' => $r->line,
                    'date' => $r->date,
                    'account' => (string) ($incomeAccounts[$r->account_id] ?? ''),
                    'payee' => $r->payee,
                    'category' => $group['label'],
                    'line_memo' => $r->line_memo,
                    'amount' => $r->amount_minor,
                    'recorded_amount' => $r->amount_minor,
                ];
                $incomeRows[] = $row;
                $mine[] = $row;
            }

            $incomeSummary[] = ['category' => $group['label'], 'count' => count($mine), 'total' => self::sum($mine), 'refs' => self::span(array_column($mine, 'ref'))];
        }

        return [
            'tags' => [
                'rows' => $tagRows,
                'summary' => ['by_tag' => $tagSummary, 'moved' => $moved],
            ],
            'charitable' => [
                'rows' => $charitableRows,
                'summary' => [
                    'money' => $money, 'goods' => $goods,
                    'money_given' => self::sum($money), 'money_refs' => self::span(array_column($money, 'ref')),
                    'not_in_money' => self::sum($goods), 'goods_refs' => self::span(array_column($goods, 'ref')),
                    'without_document' => count(array_filter($charitableRows, static fn (array $r): bool => $r['mark'] !== null)),
                ],
            ],
            'medical' => [
                'rows' => $medicalRows,
                'summary' => [
                    'total' => self::sum($medicalRows),
                    'refs' => self::span(array_column($medicalRows, 'ref')),
                    'by_account' => array_map(static fn (string $name, array $rows): array => ['name' => $name, 'count' => count($rows), 'total' => self::sum($rows), 'refs' => self::span(array_column($rows, 'ref'))], array_keys($byAccount), array_values($byAccount)),
                    'by_payee' => array_map(static fn (string $name, array $rows): array => ['name' => $name, 'count' => count($rows), 'total' => self::sum($rows)], array_map('strval', array_keys($byPayee)), array_values($byPayee)),
                ],
            ],
            'payments' => [
                'rows' => $paymentRows,
                'summary' => ['payees' => $payees, 'withholding' => $withholdingSummary, 'statements' => $statements, 'statements_total' => self::sum($statements)],
            ],
            'gains' => [
                'rows' => $gainRows,
                'summary' => ['short' => $termSummary($gainsOf('GNS')), 'long' => $termSummary($gainsOf('GNL')), 'apart' => $gainsOf('GNX')],
            ],
            'income' => [
                'rows' => $incomeRows,
                'summary' => ['by_category' => $incomeSummary, 'total' => self::sum($incomeRows), 'refs' => self::span(array_column($incomeRows, 'ref'))],
            ],
        ];
    }

    /** Whether anything at all counts in the year: a tagged item, a payment, a document or a sale (mockup package-empty). */
    public function hasAnything(int $year, ?array $data = null): bool
    {
        if (TaxDocument::query()->kept()->where('tax_year', $year)->exists() || TaxPayment::query()->where('tax_year', $year)->exists() || TaxManualItem::query()->where('tax_year', $year)->exists()) {
            return true;
        }

        $data ??= $this->year($year);

        return $data['tags']['rows'] !== [] || $data['gains']['rows'] !== [];
    }

    /**
     * The references of the Medical list's items, by "transaction|line".
     *
     * @return array<string, string>
     */
    public function medicalRefs(int $year): array
    {
        return array_column($this->year($year)['medical']['rows'], 'ref', 'key');
    }

    /**
     * The charitable rows by key ("money|transaction|line", "goods|id").
     *
     * @return array<string, array<string, mixed>>
     */
    public function charitableRows(int $year): array
    {
        return array_column($this->year($year)['charitable']['rows'], null, 'key');
    }

    /**
     * The references of the Gains tab's pieces, by "sale|origin|term".
     *
     * @return array<string, string>
     */
    public function gainRefs(int $year): array
    {
        return array_column($this->year($year)['gains']['rows'], 'ref', 'key');
    }

    public static function gainKey(object $piece): string
    {
        return $piece->saleActivityId.'|'.$piece->originActivityId.'|'.$piece->term->value;
    }

    /**
     * "MED-1, MED-4, MED-34 to MED-35": a list of references, runs written
     * as "A to B" (mockup package-pdf).
     *
     * @param  list<string>  $refs
     */
    public static function span(array $refs): string
    {
        if ($refs === []) {
            return '';
        }

        $parts = [];
        $runStart = $previous = null;
        $prefix = null;

        $flush = static function () use (&$parts, &$runStart, &$previous, &$prefix): void {
            if ($runStart !== null) {
                $parts[] = $runStart === $previous ? $prefix.'-'.$runStart : $prefix.'-'.$runStart.' to '.$prefix.'-'.$previous;
            }
        };

        foreach ($refs as $ref) {
            [$p, $n] = explode('-', $ref, 2);
            $n = (int) $n;

            if ($p === $prefix && $previous !== null && $n === $previous + 1) {
                $previous = $n;

                continue;
            }

            $flush();
            $prefix = $p;
            $runStart = $previous = $n;
        }

        $flush();

        return implode(', ', $parts);
    }

    /** @param  list<array<string, mixed>>  $rows */
    public static function sum(array $rows): Money
    {
        return Money::ofMinor(array_sum(array_map(static fn (array $r): int => (int) $r['amount'], $rows)));
    }

    /**
     * Kept documents of every year that name a transaction or a line, and
     * every kept document's title, for the Document column.
     *
     * @return array{transactions: array<int, list<int>>, lines: array<int, list<int>>, by_id: array<int, string>}
     */
    private function documentsFor(int $year): array
    {
        $kept = TaxDocument::query()->kept()->orderBy('id')->pluck('title', 'id');
        $out = ['transactions' => [], 'lines' => [], 'by_id' => $kept->all()];

        foreach (TaxDocumentLink::query()->whereIn('tax_document_id', $kept->keys())->where(fn ($q) => $q->whereNotNull('transaction_id')->orWhereNotNull('transaction_split_id'))->orderBy('tax_document_id')->get() as $link) {
            if ($link->transaction_split_id !== null) {
                $out['lines'][$link->transaction_split_id][] = (int) $link->tax_document_id;
            } else {
                $out['transactions'][$link->transaction_id][] = (int) $link->tax_document_id;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function paymentRow(TaxPayment $payment, string $ref): array
    {
        $transaction = $payment->transaction;

        return [
            'kind_of_row' => 'payment',
            'payment_id' => $payment->id,
            'paid_to' => $payment->paid_to,
            'kind' => $payment->kindLabel(),
            'period' => $payment->period,
            'due_on' => $payment->due_on?->format('Y-m-d'),
            'paid_on' => $payment->paid_on?->format('Y-m-d'),
            'ref' => $ref,
            'key' => 'payment|'.$payment->id,
            'transaction_id' => $payment->transaction_id,
            'split_line_id' => $payment->transaction_split_id,
            'line' => $payment->line?->position,
            'date' => $payment->paid_on?->format('Y-m-d'),
            'tax_year' => $payment->tax_year,
            'moved_from' => null, 'moved_reason' => null,
            'account' => $transaction?->account?->name,
            'payee' => $transaction?->payee,
            'bank_text' => $transaction?->bank_text,
            'category' => null,
            'line_memo' => $payment->line?->memo,
            'tag' => null, 'purpose' => null, 'set_by' => null, 'rule_id' => null,
            'amount' => (int) $payment->amount_minor,
            'recorded_amount' => $transaction === null ? null : ($payment->line !== null ? $payment->line->amount_minor : $transaction->amount_minor),
        ];
    }

    /**
     * WHF and WHS for the federal and state withholding tags (by their
     * names, which the person can change), WHO-, WHO2- for any other.
     *
     * @param  array<int, string>  $taken
     */
    private static function withholdingPrefix(TaxTag $tag, array $taken): string
    {
        $name = mb_strtolower($tag->name);
        $want = str_contains($name, 'federal') ? 'WHF' : (str_contains($name, 'state') ? 'WHS' : 'WHO');
        $prefix = $want;
        $n = 1;

        while (in_array($prefix, $taken, true)) {
            $prefix = $want.(++$n);
        }

        return $prefix;
    }

    private static function withheldLabel(string $tagName): string
    {
        $label = trim((string) preg_replace('/^withholding\s*:\s*/i', '', $tagName));

        return $label === '' ? $tagName : mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1);
    }

    /**
     * @param  array<string, mixed>  $r  a row of Gains::pieces()
     * @return array<string, mixed>
     */
    private static function gainRow(array $r, string $ref, bool $apart): array
    {
        $piece = $r['piece'];

        return [
            'ref' => $ref,
            'key' => self::gainKey($piece),
            'sale_activity_id' => (int) $piece->saleActivityId,
            'what' => $r['what'],
            'account' => $r['account']->name,
            'symbol' => $r['symbol'],
            'origin_activity_id' => (int) $piece->originActivityId,
            'quantity' => (string) $piece->quantity,
            'acquired' => $piece->acquiredOn,
            'sold' => $piece->soldOn,
            'term' => $piece->term->value,
            'proceeds' => $piece->proceeds->minor(),
            'basis' => $piece->basis?->minor(),
            'gain' => $piece->gain()?->minor(),
            'basis_missing' => $r['basis_missing'],
            'tax_advantaged' => $r['tax_advantaged'],
            'left_out_because' => $apart ? ($r['basis_missing'] ? 'Basis missing' : 'Tax-advantaged account') : null,
            'amount' => $apart ? 0 : (int) $piece->gain()?->minor(),
        ];
    }
}
