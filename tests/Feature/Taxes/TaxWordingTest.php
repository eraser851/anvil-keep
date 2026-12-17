<?php

namespace Tests\Feature\Taxes;

use App\Models\Rule;
use App\Models\TaxPayment;
use App\Money\Money;
use App\Rules\RuleService;
use App\Taxes\ManualItemService;
use App\Taxes\PaymentService;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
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

        $taxes = [route('taxes'), route('taxes', ['year' => 2026]), route('taxes', ['year' => 2025]), route('taxes.tags'), route('taxes.tags.edit', $medical), route('taxes.tags.show', [$medical, 'year' => 2026]), route('taxes.tags.show', [$medical, 'year' => 2025]),
            route('taxes.payments', ['year' => 2026]), route('taxes.payments', ['year' => 2027]), route('taxes.payments', ['year' => 2025]), route('taxes.payments', ['year' => 2028]),
            route('taxes.payments.create', ['year' => 2026]), route('taxes.payments.create', ['transaction' => $unrecorded->id]), route('taxes.payments.create', ['year' => 2026, 'statement' => 1]),
            route('taxes.payments.edit', $payment), route('taxes.payments.edit', $waiting), route('taxes.payments.edit', $statement), route('taxes.payments.paychecks', ['year' => 2026]),
            route('taxes.payments.target', ['year' => 2026, 'paid_to' => 'Federal']), route('taxes.payments.target', ['year' => 2027, 'paid_to' => 'State']),
            route('taxes.medical', ['year' => 2026]), route('taxes.medical', ['year' => 2026, 'account' => $account->id]), route('taxes.medical', ['year' => 2025]),
            route('taxes.charitable', ['year' => 2026]), route('taxes.charitable', ['year' => 2025]), route('taxes.gifts.create', ['year' => 2026]), route('taxes.gifts.edit', $gift),
            route('taxes.income', ['year' => 2026]), route('taxes.income', ['year' => 2025]), route('taxes.gains', ['year' => 2026]), route('taxes.gains', ['year' => 2025])];
        $others = [route('transactions.edit', $t), route('transactions.edit', $irs), route('transactions.edit', $unrecorded), route('categories.tag', $doctor), route('rules.edit', $rule), route('rules.apply'), route('spending', ['month' => 'all'])];

        foreach ([...$taxes, ...$others] as $url) {
            $text = strtolower($this->get($url)->assertOk()->getContent());
            foreach (self::FORBIDDEN as $word) {
                $this->assertStringNotContainsString($word, $text, "{$url} says \"{$word}\".");
            }
        }

        foreach ($taxes as $url) {
            $x = $this->xpath($this->htmlDocument($this->get($url)->getContent()));
            $notes = $x->query('//main//*[@data-tax-disclaimer]');
            $this->assertSame(1, $notes->length, "{$url} carries the disclaimer once.");
            $this->assertSame(self::DISCLAIMER, trim($notes->item(0)->textContent));
            $this->assertSame('note', $notes->item(0)->getAttribute('role'));
        }
    }
}
