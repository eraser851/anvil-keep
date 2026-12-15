<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Invest\Lots;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Account;
use App\Models\Security;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.5, decision (iiii): a split's dropped fraction is shown (plan
 * section D: a part below the security's decimal places is cut from the lots
 * and listed, "0.000001 dropped by the split; record any cash in lieu").
 * The split's preview says what falls below the places, or that nothing does
 * (mockup act-split.html); its row in Activity and on the holding's page says
 * how much was dropped, exactly: a plain decimal when it has one, else a
 * fraction in lowest terms. Nothing is shown for a split that drops nothing.
 */
class SplitDroppedFractionTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    private Account $brokerage;

    private Security $qrtz;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $this->brokerage = $this->account('Harborview Brokerage', AccountKind::Brokerage, '10000.00', '2025-10-31');
        $this->qrtz = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);
    }

    /** @param  array<string, mixed>  $fields */
    private function send(string $kind, array $fields, string $action = 'save'): TestResponse
    {
        return $this->from(route('plan.investments.activity.form', $kind))->post(route('plan.investments.activity.store', $kind), $fields + ['action' => $action]);
    }

    private function opening(string $quantity, string $acquired = '2024-06-03'): void
    {
        $this->send('opening', ['account' => $this->brokerage->id, 'date' => '2025-10-31', 'security' => $this->qrtz->id, 'quantity' => $quantity, 'acquired_on' => $acquired, 'basis' => '500.00'])->assertRedirect();
    }

    /** @return array<string, string> */
    private function split(string $new, string $old): array
    {
        return ['account' => $this->brokerage->id, 'date' => '2026-07-20', 'security' => $this->qrtz->id, 'ratio_new' => $new, 'ratio_old' => $old];
    }

    public function test_a_reverse_split_that_drops_a_fraction_says_how_much_in_its_preview_its_row_and_the_holding(): void
    {
        $this->opening('10.000015');

        $this->send('split', $this->split('1', '10'), 'preview')->assertRedirect(route('plan.investments.activity.form', 'split'));
        $this->assertSame(0, DB::table('investment_activities')->where('kind', 'split')->count(), 'the preview saves nothing');
        $this->get(route('plan.investments.activity.form', 'split'))->assertOk()
            ->assertSeeInOrder(['Lots left: QRTZ in Harborview Brokerage', '1<span class="qf">.000001</span>', 'A fraction of 0.0000005 QRTZ falls below 6 decimal places and is dropped from the lots. Record any cash in lieu paid for it.'], false);

        $this->send('split', $this->split('1', '10'))->assertRedirect();
        $this->assertSame(['1.000001'], DB::table('lots')->pluck('quantity_open')->map(fn ($q): string => (string) $q)->all());

        $row = '1:10, a reverse split: every open lot ÷ 10; a fraction of 0.0000005 QRTZ was dropped (record any cash in lieu)';
        $this->get(route('plan.investments.activity'))->assertOk()->assertSee($row);
        $this->get(route('plan.investments.holding', [$this->brokerage->id, $this->qrtz->id, 'date' => '2026-10-24']))->assertOk()->assertSee($row);
    }

    public function test_a_fraction_with_no_exact_decimal_is_shown_as_a_fraction_added_up_over_the_lots(): void
    {
        $this->opening('1', '2024-06-03');
        $this->opening('2', '2025-01-15');
        $this->send('split', $this->split('1', '3'))->assertRedirect();

        // 1 / 3 keeps 0.333333 and drops 1/3,000,000; 2 / 3 keeps 0.666666 and drops 2/3,000,000: 1/1,000,000 in all.
        $this->assertSame(['0.333333', '0.666666'], DB::table('lots')->orderBy('acquired_on')->pluck('quantity_open')->map(fn ($q): string => (string) $q)->all());
        $dropped = app(Lots::class)->droppedBySplit();
        $this->assertSame(['1/1000000'], array_map('strval', array_values($dropped)));
        $this->get(route('plan.investments.activity'))->assertOk()->assertSee('a fraction of 0.000001 QRTZ was dropped');

        // A single lot: a third of a millionth has no exact decimal.
        DB::table('investment_activities')->where('kind', 'opening')->where('quantity', '2.000000')->delete();
        app(Lots::class)->rebuild();
        $this->get(route('plan.investments.activity'))->assertOk()->assertSee('a fraction of 1/3,000,000 QRTZ was dropped (record any cash in lieu)');
    }

    public function test_a_split_that_drops_nothing_says_so_in_its_preview_and_nothing_on_its_row(): void
    {
        $this->opening('40.197673');

        $this->send('split', $this->split('4', '1'), 'preview')->assertRedirect();
        $this->get(route('plan.investments.activity.form', 'split'))->assertOk()
            ->assertSee('Nothing falls below 6 decimal places, so nothing is dropped.');

        $this->send('split', $this->split('4', '1'))->assertRedirect();
        $this->send('split', ['date' => '2026-08-03'] + $this->split('1', '2'))->assertRedirect();
        $this->assertSame([], app(Lots::class)->droppedBySplit(), '160.790692 halves exactly to 80.395346');
        $this->get(route('plan.investments.activity'))->assertOk()
            ->assertSee('4:1: every open lot × 4')
            ->assertSee('1:2, a reverse split: every open lot ÷ 2')
            ->assertDontSee('was dropped');
    }
}
