<?php

namespace Tests\Feature\Taxes;

use App\Models\Account;
use App\Models\Category;
use App\Models\Rule;
use App\Models\TaxTag;
use App\Models\TaxTagDismissal;
use App\Models\TransactionSplit;
use App\Taxes\TagTotals;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheTaxYear;
use Tests\TestCase;

/**
 * Keep 0.6, step 6, against the fixture's tax year (KEEP_0.6_PLAN.md,
 * "Done when"): the household's tags built through Keep's own services
 * (BuildsTheTaxYear) count, for 2026 and for the edges of 2025 and 2027,
 * exactly what HouseholdTax/expected.json works out without Keep's code, to
 * the cent: every tag's items and total (Z21: what was spent, given,
 * withheld or paid), who tagged each item, every item itself, and the moved
 * items. No untagged paycheck line (Social Security, Medicare, the premium)
 * counts in any tag's total.
 */
class HouseholdTaxTagsTest extends TestCase
{
    use BuildsTheTaxYear;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_every_tags_total_for_2026_and_its_edges_is_the_fixtures_to_the_cent(): void
    {
        $this->buildTheTaxYear();
        $expected = $this->taxExpected();
        $totals = app(TagTotals::class);

        foreach (['2025', '2026', '2027'] as $year) {
            $byTag = $totals->byTag((int) $year)->keyBy(fn (array $row): int => $row['tag']->id);

            foreach ($expected['tags_by_year'][$year] as $key => $want) {
                $row = $byTag[$this->taxTags[$key]->id];
                $this->assertSame($want['name'], $row['tag']->name);
                $this->assertSame($want['purpose'], $row['tag']->purpose->value);
                $this->assertSame([$want['count'], $want['total']], [$row['count'], $row['total']->minor()], "{$want['name']} in {$year}");
            }
        }

        $byTag = $totals->byTag(2026)->keyBy(fn (array $row): int => $row['tag']->id);
        foreach ($expected['set_by_2026'] as $key => $by) {
            $want = ['rule' => $by['rule'] ?? 0, 'category' => $by['category'] ?? 0, 'you' => $by['you'] ?? 0];
            $got = $byTag[$this->taxTags[$key]->id]['by'];
            $this->assertSame($want, ['rule' => $got['rule'], 'category' => $got['category'], 'you' => $got['you']], "who tagged {$key}");
        }
    }

    /**
     * Each total on the Year tab links to its tag's list for that year, and
     * the list's rows add up to it, to byTag()'s total and to expected.json,
     * for every tag in 2025, 2026 and 2027: moved items counted where they
     * were moved, a refund lowering the total (Z5, Z21).
     */
    public function test_each_tags_list_adds_up_to_the_year_tabs_total(): void
    {
        $this->buildTheTaxYear();
        $expected = $this->taxExpected();

        foreach (['2025', '2026', '2027'] as $year) {
            $byTag = app(TagTotals::class)->byTag((int) $year)->keyBy(fn (array $row): int => $row['tag']->id);
            $yearPage = $this->xpath($this->htmlDocument($this->get(route('taxes', ['year' => $year]))->assertOk()->getContent()));

            foreach ($expected['tags_by_year'][$year] as $key => $want) {
                $tag = $this->taxTags[$key];
                $url = route('taxes.tags.show', [$tag, 'year' => $year]);
                $html = $this->get($url)->assertOk()->getContent();
                $x = $this->xpath($this->htmlDocument($html));

                $rows = $x->query('//table[@data-tag-items]/tbody/tr');
                $sum = 0;
                foreach ($rows as $row) {
                    $sum += (int) $row->getAttribute('data-amount-minor');
                }

                $this->assertSame($want['count'], $rows->length, "{$want['name']} in {$year}: rows");
                $this->assertSame($want['total'], $sum, "{$want['name']} in {$year}: the rows' sum");
                $this->assertSame($byTag[$tag->id]['total']->minor(), $sum);

                if ($want['count'] > 0) {
                    $this->assertSame($byTag[$tag->id]['total']->format(), trim($x->query('//*[@data-tag-total]')->item(0)->textContent));
                    // The Year tab's total for the tag links here, and shows the same figure.
                    $link = $yearPage->query('//a[@href="'.$url.'"]')->item(0);
                    $this->assertNotNull($link, "The Year tab of {$year} links to {$want['name']}'s list.");
                    $this->assertStringStartsWith($byTag[$tag->id]['total']->format(), trim($link->textContent));
                } else {
                    $this->assertStringContainsString("Nothing tagged {$want['name']} counts in {$year}.", $html);
                }
            }
        }

        // The moved items say so, with their reasons, in the year they count in.
        $page = $this->get(route('taxes.tags.show', [$this->taxTags['char'], 'year' => 2026]))->getContent();
        $this->assertStringContainsString('Moved from 2027: “Given at the hospice&#039;s gala on December 12, 2026; the card was charged January 2”', $page);
        $this->assertStringContainsString('Moved from 2027: “Fourth-quarter payment for 2026”', $this->get(route('taxes.tags.show', [$this->taxTags['estfed'], 'year' => 2026]))->getContent());
    }

    public function test_every_2026_item_is_the_fixtures_and_no_untagged_paycheck_line_counts(): void
    {
        $this->buildTheTaxYear();
        $expected = $this->taxExpected();
        $accounts = Account::query()->pluck('name', 'id');
        $tagNames = TaxTag::query()->pluck('name', 'id');
        $rules = Rule::query()->pluck('position', 'id');
        $labels = Category::query()->with('group')->get()->mapWithKeys(fn (Category $c): array => [$c->id => $c->label()]);

        $mine = app(TagTotals::class)->items(2026)->map(fn (object $i): array => [
            $i->date, $accounts[$i->account_id], $i->payee, $i->category === null ? null : $labels[$i->category], $i->line_memo,
            $tagNames[$i->tax_tag_id], $i->amount_minor, $i->set_by, $i->rule_id === null ? null : $rules[$i->rule_id],
            (string) $i->tax_year, $i->moved_from === null ? null : (string) $i->moved_from, $i->moved_reason,
        ])->sort()->values()->all();

        $theirs = collect($expected['items_2026'])->map(fn (array $i): array => [
            $i['date'], $i['account_name'], $i['payee'], $i['category'], $i['line_memo'],
            $i['tag_name'], $i['amount'], $i['set_by'], $i['rule'],
            $i['tax_year'], $i['moved_from'], $i['reason'],
        ])->sort()->values()->all();

        $this->assertCount(116, $theirs);
        $this->assertSame($theirs, $mine);

        // The moved items: both count in 2026, from 2027, with their reasons; nothing counts in 2027.
        $moved = app(TagTotals::class)->items(2026)->whereNotNull('moved_from');
        $this->assertSame(
            collect($expected['moved'])->map(fn (array $m): array => [$m['date'], $m['tag_name'], $m['reason']])->sortBy(0)->values()->all(),
            $moved->map(fn (object $i): array => [$i->date, $tagNames[$i->tax_tag_id], $i->moved_reason])->sortBy(0)->values()->all(),
        );
        $this->assertCount(0, app(TagTotals::class)->items(2027));

        // No Social Security, Medicare or premium line carries a tag, in any year; 26 paychecks have three each.
        $untagged = ['Taxes › Payroll taxes', 'Bills › Insurance'];
        foreach ([2025, 2026, 2027] as $year) {
            foreach (app(TagTotals::class)->items($year) as $item) {
                $this->assertNotContains($item->category === null ? null : $labels[$item->category], $untagged);
            }
        }
        $lines = TransactionSplit::query()->whereIn('category_id', Category::query()->whereIn('name', ['Payroll taxes', 'Insurance'])->select('id'))
            ->whereHas('transaction', fn ($q) => $q->where('bank_text', 'like', 'BRIGHTLINE LOGISTICS PAYROLL%'))->get();
        $this->assertCount(26 * 3, $lines);
        $this->assertSame(0, $lines->filter(fn (TransactionSplit $l): bool => $l->tagLinks()->exists())->count());

        // The birthday cards: tagged by rule 15 on import, taken off by the person, remembered.
        $this->assertSame(1, TaxTagDismissal::query()->where('rule_id', $this->taxRules[15]->id)->count());
    }
}
