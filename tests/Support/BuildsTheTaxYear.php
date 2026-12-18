<?php

namespace Tests\Support;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Categories\CategoryKind;
use App\Categories\CategoryService;
use App\Imports\Csv\CsvColumns;
use App\Imports\Csv\DateFormat;
use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Models\Rule;
use App\Models\TaxDocument;
use App\Models\TaxManualItem;
use App\Models\TaxPayment;
use App\Models\TaxTag;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use App\Rules\RuleService;
use App\Taxes\DocumentService;
use App\Taxes\ManualItemService;
use App\Taxes\PaymentService;
use App\Taxes\StarterTags;
use App\Taxes\TagService;
use App\Transactions\SplitLine;
use App\Transactions\TransactionService;
use RuntimeException;

/**
 * The household's tax year 2026 (KEEP_0.6_PLAN.md, section H; the fixture in
 * HouseholdTax/tax.json), built through Keep's own services on top of the
 * year (BuildsTheYear and its 0.2 plans), as a person would:
 *
 * - the Taxes group and its four categories, made by hand;
 * - the starter tags ticked (the six tax.json lists), and Childcare's note;
 * - the categories' suggested tags, and the past tagged through "Apply to
 *   past" (from no day: every past transaction in each);
 * - the three rules that add a tag, each applied to the past;
 * - every 2026 paycheck split into its six lines, the two income-tax lines
 *   tagged by hand;
 * - the new rows from October 25, 2026 to January 14, 2027 imported, a file
 *   per account, then given their categories (one batch per category),
 *   names and memos; the November 18 Walgreens purchase split with its tag
 *   kept on the prescription line only; the tag taken off the birthday
 *   cards; the HSA's pharmacy row tagged by hand; and the two January items
 *   moved to 2026, each with its reason;
 * - the four federal estimated payments, each recorded from the transaction
 *   that paid it (the January 14, 2027 one for 2026), the federal target with
 *   its note, and the gift not in money at the value the person stated
 *   (0.6's step 8).
 *
 * - the five documents of the vault (0.6's step 7), synthetic PDFs made by
 *   HouseholdTax/documents.php, each added through Taxes › Documents' own
 *   service (so encrypted), with what each supports: tags, the gift not in
 *   money, the moved gift's card charge.
 *
 * The 0.5 investments are not
 * built by buildTheTaxYear(): none of their rows can take a tag, so no tag
 * figure reads them; addTheTaxYearsInvestments() adds them for money in by
 * category and the Gains tab.
 */
trait BuildsTheTaxYear
{
    use BuildsTheYear;

    /** @var array<string, mixed> tax.json */
    protected array $tax = [];

    /** @var array<string, TaxTag> by tax.json's key */
    protected array $taxTags = [];

    /** @var array<int, Rule> by tax.json's order */
    protected array $taxRules = [];

    /** @var array<string, TaxPayment> by tax.json's id */
    protected array $taxPayments = [];

    /** @var array<string, TaxManualItem> by tax.json's id */
    protected array $taxItems = [];

    /** @var array<string, TaxDocument> by tax.json's id ("d1") */
    protected array $taxDocuments = [];

    /** @var array<string, string> the synthetic files' bytes by tax.json's id */
    protected array $taxDocumentBytes = [];

    /** @return array<string, mixed> */
    protected function taxData(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdTax/tax.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    protected function taxExpected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdTax/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function buildTheTaxYear(): void
    {
        $this->buildTheYear();
        $this->addTheYearsPlans();
        $this->tax = $tax = $this->taxData();
        $tags = app(TagService::class);

        // The Taxes group and its categories, made by the person.
        $this->at('2026-10-24 13:00');
        foreach ($tax['categories_added'] as $added) {
            $group = app(CategoryService::class)->addGroup($added['group'], CategoryKind::from($added['kind']));
            foreach ($added['names'] as $name) {
                app(CategoryService::class)->add($group, $name, CategoryKind::from($added['kind']));
            }
        }

        // The starter list, the six names ticked, in the list's order; then Childcare's note.
        $this->at('2026-10-24 13:05');
        $keys = array_column($tax['tags'], 'key', 'name');
        $tags->addStarters(array_column($tax['tags'], 'name'));
        foreach ($tax['tags'] as $row) {
            $tag = TaxTag::query()->where('name', $row['name'])->firstOrFail();
            if ($tag->purpose->value !== $row['purpose'] || $tag->position !== $row['position'] || ! array_key_exists($row['name'], StarterTags::all())) {
                throw new RuntimeException("The starter tag {$row['name']} is not as tax.json has it.");
            }
            if ($row['note'] !== null) {
                $tags->edit($tag, $tag->name, $tag->purpose, $row['note']);
            }
            $this->taxTags[$keys[$row['name']]] = $tag->refresh();
        }

        // The categories' suggested tags, and the past through "Apply to past".
        $this->at('2026-10-24 13:10');
        foreach ($tax['category_suggestions'] as $s) {
            $category = $this->category($s['category']);
            $tags->suggest($category, $this->taxTags[$s['tag']]);
            $tags->applyCategoryPast($category->refresh());
        }

        // The rules that add a tag, each applied to the past as it is made.
        $this->at('2026-10-24 13:15');
        foreach ($tax['rules_added'] as $r) {
            $rule = app(RuleService::class)->add([
                'name' => $r['name'],
                'match_field' => $r['when']['field'] === 'bank' ? Rule::BANK : Rule::PAYEE,
                'match_op' => match ($r['when']['op']) {
                    'contains' => Rule::CONTAINS,
                    'starts with' => Rule::STARTS_WITH,
                    default => Rule::IS,
                },
                'match_text' => $r['when']['text'],
                'tax_tag_id' => $this->taxTags[$r['set']['tag']]->id,
                'enabled' => $r['on'],
            ]);
            if ($rule->position !== $r['order']) {
                throw new RuntimeException("The rule {$r['name']} is number {$rule->position}, not {$r['order']}.");
            }
            app(RuleService::class)->applyToPast($rule);
            $this->taxRules[$r['order']] = $rule;
        }

        // The new rows, a file per account, then their categories, names and memos.
        $this->at('2027-01-16 09:00');
        $this->importTheNewRows();

        // Every 2026 paycheck split into its six lines; the income-tax lines tagged by hand.
        $this->at('2027-01-17 10:00');
        $this->splitThePaychecks();

        // What the person did by hand.
        $this->at('2027-01-18 10:00');
        foreach ($tax['split_tags'] as $s) {
            $transaction = $this->taxRow($s['row']);
            $new = $this->newRow($s['row']);
            app(TransactionService::class)->edit($transaction, [
                'splits' => array_map(fn (array $l): SplitLine => new SplitLine($this->category($l[0])?->id, Money::ofMinor($l[1]), $l[2] ?? null), $new['split']),
                'tag_lines' => [$this->taxTags[$s['tag']]->id => [$s['line']]],
            ]);
        }
        foreach ($tax['dismissed'] as $d) {
            $transaction = $this->taxRow($d['row']);
            $keep = $tags->linksOn($transaction)->pluck('tax_tag_id')->reject(fn (int $id): bool => $id === $this->taxTags[$d['tag']]->id)->values()->all();
            $tags->choose($transaction, $keep);
        }
        foreach ($tax['by_hand'] as $h) {
            $transaction = $this->taxRow($h['row']);
            $tags->choose($transaction, [...$tags->linksOn($transaction)->pluck('tax_tag_id')->all(), $this->taxTags[$h['tag']]->id]);
        }

        $this->at('2027-01-20 09:00');
        foreach ($tax['moved'] as $m) {
            $tags->moveYear($this->taxRow($m['row']), (int) $m['to_year'], $m['reason']);
        }

        // The payments, each recorded from the transaction that paid it; the target; the gift not in money.
        $this->at('2027-01-20 09:30');
        $this->recordThePayments();

        // The vault: the five documents as they arrived, each with what it supports.
        $this->at('2027-01-20 09:45');
        $this->addTheDocuments();
    }

    /** Keep 0.6, step 7: tax.json's documents, encrypted into the vault, and their links. */
    private function addTheDocuments(): void
    {
        $make = require base_path('tests/Support/HouseholdTax/documents.php');
        $this->taxDocumentBytes = $make($this->tax['documents']);
        $kinds = array_flip(TaxDocument::KINDS);
        $service = app(DocumentService::class);

        foreach ($this->tax['documents'] as $d) {
            $document = $service->add([
                'tax_year' => (int) $d['tax_year'],
                'title' => $d['title'],
                'kind' => $kinds[$d['kind']],
                'from' => $d['from'],
                'received_on' => $d['received_on'],
                'note' => $d['note'],
            ], $d['id'].'.pdf', $this->taxDocumentBytes[$d['id']]);
            $transactions = [];
            $tags = [];

            foreach ($d['links'] as $link) {
                if (isset($link['tag'])) {
                    $tags[] = $this->taxTags[$link['tag']]->id;
                } elseif (isset($link['row'])) {
                    $transactions[] = $this->taxRow($link['row'])->id;
                } elseif (isset($link['manual_item'])) {
                    $item = $this->taxItems[$link['manual_item']];
                    app(ManualItemService::class)->update($item, [
                        'tax_year' => $item->tax_year,
                        'tag' => $item->tag,
                        'date' => $item->date->format('Y-m-d'),
                        'recipient' => $item->recipient,
                        'description' => $item->description,
                        'amount' => $item->amount(),
                        'note' => $item->note,
                        'document' => $document->id,
                    ]);
                }
            }

            if ($transactions !== [] || $tags !== []) {
                $service->link($document, $transactions, $tags);
            }

            $this->taxDocuments[$d['id']] = $document->refresh();
        }
    }

    /** Keep 0.6, step 8: tax.json's payments (from their rows), targets and gifts not in money. */
    private function recordThePayments(): void
    {
        $kinds = ['Estimated' => TaxPayment::ESTIMATED, 'With an extension' => TaxPayment::EXTENSION, 'Other' => TaxPayment::OTHER];

        foreach ($this->tax['payments'] as $p) {
            $row = $this->newRowById($p['row']);
            $this->taxPayments[$p['id']] = app(PaymentService::class)->record([
                'tax_year' => (int) $p['tax_year'],
                'paid_to' => $p['paid_to'],
                'kind' => $kinds[$p['kind']],
                'period' => $p['period'],
                'due_on' => $p['due_on'],
                'paid_on' => $p['paid_on'],
                'amount' => Money::ofMinor($p['amount']),
            ], $this->taxRow($row));
        }

        foreach ($this->tax['targets'] as $t) {
            app(PaymentService::class)->setTarget((int) $t['tax_year'], $t['paid_to'], Money::ofMinor($t['amount']), $t['note']);
        }

        foreach ($this->tax['manual_items'] as $m) {
            $this->taxItems[$m['id']] = app(ManualItemService::class)->add([
                'tax_year' => (int) $m['tax_year'],
                'tag' => $this->taxTags[$m['tag']],
                'date' => $m['date'],
                'recipient' => $m['recipient'],
                'description' => $m['description'],
                'amount' => Money::ofMinor($m['value']),
            ]);
        }
    }

    /**
     * The 0.5 extension under the tax year (HouseholdInvest, as
     * HoldingsAndGainsFixtureTest adds it with the household under it): the
     * investment accounts, the HSA made an investment account, and every
     * activity through Keep's own path. Its dividends and the brokerage's
     * interest are money in (expected.json's income_by_category reads them);
     * its sales are the Gains tab's.
     */
    protected function addTheTaxYearsInvestments(): void
    {
        $this->at('2027-01-20 10:00');
        $invest = InvestFixture::invest();
        $accounts = ['hsa' => $this->accounts['hsa']->id];
        foreach ($invest['new_accounts'] as $a) {
            $accounts[$a['key']] = app(AccountService::class)->add($a['name'], AccountKind::from($a['kind']), Money::ofMinor($a['opening_cash']), $a['opened'], $a['institution'], null, $a['tax_advantaged'])->id;
        }
        foreach ($invest['changed_accounts'] as $a) {
            app(AccountService::class)->update($this->accounts[$a['key']]->refresh(), ['kind' => AccountKind::from($a['kind']), 'tax_advantaged' => $a['tax_advantaged']]);
        }
        InvestFixture::addThroughKeep(['accounts' => $accounts, 'securities' => InvestFixture::insertSecurities($accounts)]);
    }

    /** @return array<string, mixed> a new row of tax.json by its id ("n02") */
    private function newRowById(string $id): array
    {
        foreach ($this->tax['new_rows'] as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        throw new RuntimeException("No new row {$id}");
    }

    /** The new rows of tax.json, imported as each account's bank would send them, then settled by hand. */
    private function importTheNewRows(): void
    {
        $rows = $this->tax['new_rows'];
        $byAccount = [];
        foreach ($rows as $row) {
            $byAccount[$row['account']][] = $row;
        }

        $columns = new CsvColumns(['Date', 'Description', 'Amount'], true, 'Date', DateFormat::YearMonthDay, 'Description', null, CsvColumns::MINUS_OUT, 'Amount', null, null);

        foreach ($byAccount as $account => $list) {
            usort($list, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
            $lines = ['Date,Description,Amount'];
            foreach ($list as $row) {
                $lines[] = sprintf('%s,"%s",%s', $row['date'], str_replace('"', '""', $row['bank']), Money::ofMinor($row['amount'])->toPlainString());
            }
            $request = new ImportRequest("{$account}-new-rows.csv", implode("\r\n", $lines)."\r\n", $this->accounts[$account]->id, $columns, false);
            $import = app(ImportService::class)->commit($request);
            if ($import->added_count !== count($list)) {
                throw new RuntimeException("{$account}: {$import->added_count} new rows added, not ".count($list));
            }
            $this->at($this->moment(5));
        }

        // Their categories, one batch per category, as the person ticks them in Spending.
        $byCategory = [];
        foreach ($rows as $row) {
            if (($row['category'] ?? null) !== null) {
                $byCategory[$row['category']][] = $this->taxRow($row)->id;
            }
        }
        foreach ($byCategory as $label => $ids) {
            app(TransactionService::class)->categorize($ids, $this->category($label)->id);
        }

        foreach ($rows as $row) {
            $transaction = $this->taxRow($row);
            $changes = [];
            if ($transaction->payee !== $row['payee']) {
                $changes['payee'] = $row['payee'];
            }
            if (($row['memo'] ?? null) !== null && $transaction->memo !== $row['memo']) {
                $changes['memo'] = $row['memo'];
            }
            if ($changes !== []) {
                app(TransactionService::class)->edit($transaction, $changes);
            }
        }
    }

    private function splitThePaychecks(): void
    {
        $splits = $this->tax['paycheck_splits'];
        $paychecks = Transaction::query()->where('bank_text', 'like', 'BRIGHTLINE LOGISTICS PAYROLL%')->whereBetween('date', ['2026-01-01', '2026-12-31'])->orderBy('date')->get();

        if ($paychecks->count() !== 26) {
            throw new RuntimeException("{$paychecks->count()} paychecks in 2026, not 26.");
        }

        foreach ($paychecks as $paycheck) {
            $lines = $splits['by_amount'][(string) $paycheck->amount_minor] ?? throw new RuntimeException("No split for the paycheck of {$paycheck->date->format('Y-m-d')}.");
            app(TransactionService::class)->edit($paycheck, [
                'splits' => array_map(fn (array $l): SplitLine => new SplitLine($this->category($l[0])->id, Money::ofMinor($l[1]), $l[2]), $lines),
            ]);
            foreach (TransactionSplit::query()->where('transaction_id', $paycheck->id)->orderBy('position')->get() as $line) {
                $tag = $lines[$line->position - 1][3];
                if ($tag !== null) {
                    app(TagService::class)->choose($line, [$this->taxTags[$tag]->id]);
                }
            }
        }
    }

    /**
     * A row of tax.json: the one transaction with its date, account and
     * amount (as expectations.php finds it).
     *
     * @param  array<string, mixed>  $row
     */
    private function taxRow(array $row): Transaction
    {
        $found = Transaction::query()
            ->where('account_id', $this->accounts[$row['account']]->id)
            ->where('date', $row['date'])
            ->where('amount_minor', $row['amount'])
            ->whereNull('investment_activity_id')
            ->get();

        if ($found->count() !== 1) {
            throw new RuntimeException('Not exactly one row for '.json_encode($row));
        }

        return $found->first();
    }

    /**
     * @param  array<string, mixed>  $ref
     * @return array<string, mixed>
     */
    private function newRow(array $ref): array
    {
        foreach ($this->tax['new_rows'] as $row) {
            if ($row['date'] === $ref['date'] && $row['account'] === $ref['account'] && $row['amount'] === $ref['amount']) {
                return $row;
            }
        }

        throw new RuntimeException('No new row '.json_encode($ref));
    }
}
