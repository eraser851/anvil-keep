<?php

namespace Tests\Feature\Plan;

use App\Accounts\AccountKind;
use App\Models\Account;
use App\Money\Money;
use App\Plan\CashFlow\AccountProjection;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\Event;
use App\Plan\CashFlow\Projection;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\TestCase;

/**
 * Keep 0.4, step 8: cash flow, worked out by Keep's own code from the
 * fixture built through its services (tests/Support/BuildsThePlan), against
 * HouseholdPlan/expected.json, which is worked out without Keep's code, to
 * the cent: for 30, 60 and 90 days, every day of each included account (its
 * events, its everyday spending and its end-of-day balance), all of them
 * added up, the low points and the warning; everyday spending switched off;
 * no cushions; Wallet cash's warning switched off; the cards with no payment
 * item; the transfers the projection leaves out.
 *
 * The year is built once, so the checks share one test.
 */
class CashFlowFiguresTest extends TestCase
{
    use BuildsThePlan;
    use RunsOnEngines;

    public function test_cash_flow_is_the_scripts_every_day_to_the_cent(): void
    {
        $this->buildThePlan();
        $expected = $this->planExpected()['cashflow'];
        $cashFlow = app(CashFlow::class);

        $this->assertSame([$this->accounts['chk']->id, $this->accounts['cash']->id], $cashFlow->accounts()->modelKeys(), 'checking and cash, by their kind');

        foreach (['d30' => [30, true], 'd60' => [60, true], 'd90' => [90, true], 'd30_no_everyday' => [30, false]] as $name => [$days, $everyday]) {
            $this->assertProjection($expected[$name], $cashFlow->project('2026-10-24', $days, $everyday), $name);
        }

        // The cards with no payment item, and the transfers out with no item behind them.
        $this->assertSame(
            array_map(static fn (array $c): array => [$c['name'], $c['balance']], $expected['cards_without_payment_item']),
            array_map(static fn (array $c): array => [$c['account']->name, $c['balance']->minor()], $cashFlow->withoutPaymentItem('2026-10-24')),
        );
        $this->assertSame([], $cashFlow->withoutPaymentItem('2026-10-24', AccountKind::Loan));
        $left = $cashFlow->notInProjection('2026-10-24');
        $this->assertSame([$expected['not_in_projection']['start'], $expected['not_in_projection']['end'], $expected['not_in_projection']['count'], $expected['not_in_projection']['total']], [$left['start'], $left['end'], $left['count'], $left['total']->minor()]);

        // No cushions: nothing goes below zero in 30 days.
        foreach (['chk', 'cash'] as $key) {
            $cashFlow->saveAccount($this->accounts[$key]->refresh(), null, Money::zero(), $key === 'cash' ? true : null);
        }
        $this->assertProjection($expected['d30_no_cushion'], $cashFlow->project('2026-10-24', 30), 'd30_no_cushion');

        // Wallet cash's warning switched off (its kind's default), its cushion back.
        $cashFlow->saveAccount($this->accounts['chk']->refresh(), null, Money::ofMinor(25000), null);
        $cashFlow->saveAccount($this->accounts['cash']->refresh(), null, Money::ofMinor(2500), null);
        $this->assertNull($this->accounts['cash']->refresh()->low_balance_warning, 'a switch that says what the kind would is stored as "by kind"');
        $this->assertProjection($expected['d30_cash_warning_off'], $cashFlow->project('2026-10-24', 30), 'd30_cash_warning_off');
    }

    private function assertProjection(array $e, Projection $p, string $name): void
    {
        $this->assertSame([$e['horizon'], $e['from'], $e['to'], $e['everyday']], [$p->horizon, $p->from, $p->to, $p->everyday], "{$name}: the horizon");

        foreach ($e['accounts'] as $key => $a) {
            $got = $p->account($this->accounts[$key]->id);
            $this->assertInstanceOf(AccountProjection::class, $got, "{$name}: {$key} is included");
            $label = "{$name}, {$this->accounts[$key]->name}";
            $this->assertSame([$a['start'], $a['cushion'], $a['warns']], [$got->start->minor(), $got->cushion->minor(), $got->warns], "{$label}: start, cushion, warning on");

            if ($a['everyday'] === null) {
                $this->assertNull($got->everyday, "{$label}: no everyday spending");
            } else {
                $ev = $got->everyday;
                $this->assertSame(
                    [$a['everyday']['start'], $a['everyday']['end'], $a['everyday']['days'], $a['everyday']['total'], $a['everyday']['count'], $a['everyday']['excluded_recurring'], $a['everyday']['refunds_not_counted']],
                    [$ev->start, $ev->end, $ev->days, $ev->total->minor(), $ev->count, $ev->excludedRecurring->minor(), $ev->refundsNotCounted->minor()],
                    "{$label}: everyday spending",
                );
            }

            $this->assertSame(
                array_map(static fn (array $d): array => [$d['day'], $d['date'], self::sortedEvents(array_map(static fn (array $x): array => [$x['name'], $x['amount'], $x['kind'], $x['since'], $x['about']], $d['events'])), $d['everyday'], $d['end']], $a['days']),
                array_map(static fn (array $d): array => [$d['day'], $d['date'], self::sortedEvents(array_map(static fn (Event $x): array => [$x->name, $x->amount->minor(), $x->kind, $x->since, $x->about], $d['events'])), $d['everyday']->minor(), $d['end']->minor()], $got->days),
                "{$label}: every day",
            );
            $this->assertSame([$a['low']['date'], $a['low']['balance']], [$got->low['date'], $got->low['balance']->minor()], "{$label}: the low point");
            $this->assertSame(
                $a['warning'] === null ? null : [$a['warning']['date'], $a['warning']['balance'], $a['warning']['cushion'], $a['warning']['cause'], $a['warning']['below']],
                $got->warning === null ? null : [$got->warning['date'], $got->warning['balance']->minor(), $got->warning['cushion']->minor(), $got->warning['cause'] ?? 'everyday spending', $got->warning['below']->minor()],
                "{$label}: the warning",
            );
            $this->assertSame($a['events_total'], $got->eventsTotal->minor(), "{$label}: the events");
            $this->assertSame($a['overdue_listed'], $got->overdueListed, "{$label}: overdue, listed only");
        }

        $this->assertCount(count($e['accounts']), $p->accounts, "{$name}: no other account");
        $this->assertSame($e['all']['start'], $p->allStart->minor(), "{$name}: all, the start");
        $this->assertSame(
            array_map(static fn (array $d): array => [$d['date'], $d['end']], $e['all']['days']),
            array_map(static fn (array $d): array => [$d['date'], $d['end']->minor()], $p->all),
            "{$name}: all, every day",
        );
        $this->assertSame([$e['all']['low']['date'], $e['all']['low']['balance']], [$p->allLow['date'], $p->allLow['balance']->minor()], "{$name}: all, the low point");
    }

    /** A day's events in one order whatever the order they were found in (the order shown is not a figure). */
    private static function sortedEvents(array $events): array
    {
        usort($events, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return $events;
    }
}
