<?php

namespace Tests\Feature\Taxes;

use App\Models\Rule;
use App\Models\TaxPayment;
use App\Money\Money;
use App\Rules\RuleService;
use App\Taxes\DocumentService;
use App\Taxes\ManualItemService;
use App\Taxes\PackageData;
use App\Taxes\PackageMaker;
use App\Taxes\PaymentService;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use Carbon\CarbonImmutable;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * The wording rules of Keep 0.6 (plan section G; Z1, Z17): Keep never says
 * "deductible", "deduction", "you owe", "you can claim", "eligible",
 * "underpaid", "penalty" or "refund estimate", in any view the tax work adds
 * or changes, on any of those screens as shown, or in docs/taxes.md; and
 * every Taxes page carries the disclaimer, once, at its top: Year, Tags,
 * Payments (with its forms, a target and the paychecks), Medical,
 * Charitable giving (with a gift's form), Money in and Gains, in each state.
 * (The package's PDF template joins the list when step 9 adds it.)
 */
class TaxWordingTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    private const FORBIDDEN = ['deductible', 'deduction', 'you owe', 'you can claim', 'eligible', 'underpaid', 'penalty', 'refund estimate'];

    private const DISCLAIMER = "Keep organizes your records for tax time. It isn't tax advice, and it doesn't file anything.";

    /** The views the tax work adds, and those it adds tax wording to. */
    private const VIEWS = [
        'taxes/tabs.blade.php', 'taxes/year.blade.php', 'taxes/tags.blade.php', 'taxes/starters.blade.php', 'taxes/tag-edit.blade.php', 'taxes/tag-fields.blade.php', 'taxes/tag-items.blade.php',
        'transactions/tags.blade.php', 'categories/tax-tag.blade.php', 'rules/form.blade.php', 'rules/apply.blade.php',
        'partials/bulk-bar.blade.php', 'imports/new-rows.blade.php', 'imports/review.blade.php',
        // Step 8: payments and withholding, medical, charitable giving, gifts not in money, money in, gains.
        'taxes/year-pick.blade.php', 'taxes/views.blade.php', 'taxes/item-row.blade.php', 'taxes/medical.blade.php', 'taxes/charitable.blade.php', 'taxes/gift-form.blade.php',
        'taxes/income.blade.php', 'taxes/gains.blade.php', 'taxes/payments.blade.php', 'taxes/payment-form.blade.php', 'taxes/target-form.blade.php', 'taxes/paychecks.blade.php',
        'investments/gains/pieces.blade.php',
        // Steps 7 and 9: the vault, the documents on the lists, the package and its PDF; the attachments' panel.
        'taxes/documents.blade.php', 'taxes/document.blade.php', 'taxes/document-delete.blade.php', 'taxes/encryption.blade.php', 'taxes/document-pick.blade.php', 'taxes/document-cell.blade.php',
        'taxes/package.blade.php', 'taxes/package-changes.blade.php', 'taxes/package-pdf.blade.php', 'transactions/attachments.blade.php',
        // The damaged-document mark: what a damaged file belongs to, on Settings › Backups and Export.
        'vault/damaged-files.blade.php',
        // The page a save stopped by another one gets (bootstrap/app.php; its words are there).
        'errors/another-save.blade.php',
    ];

    public function test_no_view_the_tax_work_touches_and_not_docs_taxes_md_uses_a_forbidden_word(): void
    {
        $files = [...array_map(static fn (string $v): string => resource_path('views/'.$v), self::VIEWS), base_path('docs/taxes.md')];
        foreach (glob(resource_path('views/taxes/*.blade.php')) ?: [] as $view) {
            $files[] = $view;
        }

        foreach (array_unique($files) as $file) {
            $this->assertFileExists($file);
            $text = strtolower((string) file_get_contents($file));
            foreach (self::FORBIDDEN as $word) {
                $this->assertStringNotContainsString($word, $text, basename($file)." says \"{$word}\".");
            }
        }
    }

    /**
     * The vault claims no more than is true: on an install that keeps its
     * application key in the data folder (app.key, the default and the
     * desktop app's way), someone who can read the whole data folder can open
     * every document. No page or doc may say the data folder alone is safe,
     * and the Documents page and the security model must say what it doesn't
     * protect against.
     */
    public function test_nothing_says_the_data_folder_alone_keeps_the_documents_safe(): void
    {
        $overclaims = [
            '/data folder alone (?:can\'t|cannot|can not)/i',
            '/only the data folder\W[^.]{0,80}(?:can\'t|cannot|can not) (?:open|read)/i',
            '/no key is (?:ever )?(?:stored )?in the (?:database or the data folder|data folder)/i',
            '/no key is ever stored in the clear/i',
            '/the application key, which is not there/i',
            '/(?:the )?vault\'s files stay encrypted/i',
        ];
        $files = [base_path('CHANGELOG.md'), ...glob(base_path('docs/*.md')) ?: [], ...glob(resource_path('views/taxes/*.blade.php')) ?: [], resource_path('views/transactions/attachments.blade.php'), ...glob(app_path('Vault/*.php')) ?: []];

        foreach ($files as $file) {
            $text = preg_replace('/\s+/', ' ', (string) file_get_contents($file));
            foreach ($overclaims as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $text, basename($file).' claims more for the encryption than is true.');
            }
        }

        $this->assertStringContainsString('someone who can read the whole data folder', (string) file_get_contents(resource_path('views/taxes/encryption.blade.php')));
        $model = preg_replace('/\s+/', ' ', (string) file_get_contents(base_path('docs/security-model.md')));
        $this->assertStringContainsString('The encryption does not protect against someone who can read the whole data folder', $model);
        $this->assertStringContainsString('`app.key`', $model);
    }

    public function test_no_tax_screen_says_one_as_shown_and_every_taxes_page_carries_the_disclaimer_once(): void
    {
        $tags = app(TagService::class);
        $medical = $tags->add('Medical and dental', TagPurpose::Medical);
        $account = $this->account();
        $doctor = $this->starter('Health › Doctor');
        $t = $this->typed($account, '2026-03-02', '-30.00', 'Kaiser', $doctor);
        $tags->choose($t, [$medical->id]);
        $rule = app(RuleService::class)->add(['name' => 'Kaiser is medical', 'match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'KAISER', 'tax_tag_id' => $medical->id]);

        // Step 8: a payment from the transaction, a copied period waiting, a statement's figure, a target and a gift.
        $estimated = $tags->add('Estimated payment: federal', TagPurpose::EstimatedPayment);
        $giving = $tags->add('Charitable giving', TagPurpose::Charitable);
        $irs = $this->typed($account, '2027-01-14', '-500.00', 'IRS');
        $tags->choose($irs, [$estimated->id]);
        $payment = app(PaymentService::class)->record(['tax_year' => 2026, 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => '4th quarter', 'due_on' => '2027-01-15', 'paid_on' => '2027-01-14', 'amount' => Money::of('500.00')], $irs);
        app(PaymentService::class)->copyPeriods(2027);
        $waiting = TaxPayment::query()->where('tax_year', 2027)->sole();
        $statement = app(PaymentService::class)->record(['tax_year' => 2026, 'paid_to' => 'State', 'kind' => TaxPayment::OTHER, 'amount' => Money::of('210.00'), 'from_statement' => true]);
        app(PaymentService::class)->setTarget(2026, 'Federal', Money::of('1750.00'), 'From my preparer');
        $gift = app(ManualItemService::class)->add(['tax_year' => 2026, 'tag' => $giving, 'date' => '2026-09-12', 'recipient' => 'Clothing Closet', 'description' => 'Two bags of clothing', 'amount' => Money::of('85.00')]);
        $unrecorded = $this->typed($account, '2026-12-15', '-300.00', 'IRS');
        $tags->choose($unrecorded, [$estimated->id]);

        // Steps 7 and 9: a document in the vault, linked to the gift; a package made, then a change.
        $document = app(DocumentService::class)->add(['tax_year' => 2026, 'title' => 'Clothing donation receipt', 'kind' => 'receipt', 'from' => 'Clothing Closet', 'received_on' => '2026-09-12', 'note' => null], 'receipt.pdf', $this->receiptPdf('synthetic receipt'));
        app(DocumentService::class)->link($document, [$t->id], []);
        $this->post(route('taxes.package.make'), ['year' => 2026, 'sections' => array_keys(PackageData::SECTIONS)])->assertOk();
        $tags->choose($this->typed($account, '2026-04-02', '-20.00', 'Kaiser', $doctor), [$medical->id]);
        $pdf = strtolower(app(PackageMaker::class)->pdfHtml(2026, array_keys(PackageData::SECTIONS), app(PackageData::class)->year(2026), CarbonImmutable::parse('2027-01-20'), null));
        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsString($word, $pdf, "The package's PDF says \"{$word}\".");
        }

        $taxes = [route('taxes'), route('taxes', ['year' => 2026]), route('taxes', ['year' => 2025]), route('taxes.tags'), route('taxes.tags.edit', $medical), route('taxes.tags.show', [$medical, 'year' => 2026]), route('taxes.tags.show', [$medical, 'year' => 2025]),
            route('taxes.payments', ['year' => 2026]), route('taxes.payments', ['year' => 2027]), route('taxes.payments', ['year' => 2025]), route('taxes.payments', ['year' => 2028]),
            route('taxes.payments.create', ['year' => 2026]), route('taxes.payments.create', ['transaction' => $unrecorded->id]), route('taxes.payments.create', ['year' => 2026, 'statement' => 1]),
            route('taxes.payments.edit', $payment), route('taxes.payments.edit', $waiting), route('taxes.payments.edit', $statement), route('taxes.payments.paychecks', ['year' => 2026]),
            route('taxes.payments.target', ['year' => 2026, 'paid_to' => 'Federal']), route('taxes.payments.target', ['year' => 2027, 'paid_to' => 'State']),
            route('taxes.medical', ['year' => 2026]), route('taxes.medical', ['year' => 2026, 'account' => $account->id]), route('taxes.medical', ['year' => 2025]),
            route('taxes.charitable', ['year' => 2026]), route('taxes.charitable', ['year' => 2025]), route('taxes.gifts.create', ['year' => 2026]), route('taxes.gifts.edit', $gift),
            route('taxes.income', ['year' => 2026]), route('taxes.income', ['year' => 2025]), route('taxes.gains', ['year' => 2026]), route('taxes.gains', ['year' => 2025]),
            route('taxes.documents', ['year' => 2026]), route('taxes.documents', ['year' => 2027]), route('taxes.documents', ['year' => 2026, 'add' => 1]), route('taxes.documents', ['year' => 2026, 'too_large' => 14889779]),
            route('taxes.documents.show', $document), route('taxes.documents.delete', $document),
            route('taxes.package', ['year' => 2026]), route('taxes.package', ['year' => 2027]), route('taxes.package.changes', ['year' => 2026])];
        $others = [route('transactions.edit', $t), route('transactions.edit', $irs), route('transactions.edit', $unrecorded), route('categories.tag', $doctor), route('rules.edit', $rule), route('rules.apply'), route('spending', ['month' => 'all'])];

        foreach ([...$taxes, ...$others] as $url) {
            $text = strtolower($this->get($url)->assertOk()->getContent());
            foreach (self::FORBIDDEN as $word) {
                $this->assertStringNotContainsString($word, $text, "{$url} says \"{$word}\".");
            }
        }

        $this->get(route('taxes.package.changes', ['year' => 2026]))->assertSeeText('Added: Tags by purpose: Kaiser, Apr 2, 2026, $20.00');

        foreach ($taxes as $url) {
            $x = $this->xpath($this->htmlDocument($this->get($url)->getContent()));
            $notes = $x->query('//main//*[@data-tax-disclaimer]');
            $this->assertSame(1, $notes->length, "{$url} carries the disclaimer once.");
            $this->assertSame(self::DISCLAIMER, trim($notes->item(0)->textContent));
            $this->assertSame('note', $notes->item(0)->getAttribute('role'));
        }
    }
}
