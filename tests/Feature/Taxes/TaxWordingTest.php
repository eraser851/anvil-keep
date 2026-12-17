<?php

namespace Tests\Feature\Taxes;

use App\Models\Rule;
use App\Rules\RuleService;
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
 * every Taxes page carries the disclaimer, once, at its top. (The package's
 * PDF template joins the list when step 9 adds it.)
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

        $taxes = [route('taxes'), route('taxes', ['year' => 2026]), route('taxes.tags'), route('taxes.tags.edit', $medical), route('taxes.tags.show', [$medical, 'year' => 2026]), route('taxes.tags.show', [$medical, 'year' => 2025])];
        $others = [route('transactions.edit', $t), route('categories.tag', $doctor), route('rules.edit', $rule), route('rules.apply'), route('spending', ['month' => 'all'])];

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
