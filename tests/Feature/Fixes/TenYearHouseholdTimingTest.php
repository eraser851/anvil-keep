<?php

namespace Tests\Feature\Fixes;

use App\Support\Month;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\TenYearHousehold;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.9 (plan decision W5): the pages that used to go over the
 * whole history, with ten years of it (tests/Support/TenYearHousehold.php,
 * about 10,000 transactions). Each page must answer within LIMIT seconds on
 * SQLite, the second time it is opened (the first compiles its views).
 *
 * Set KEEP_TIMINGS=1 to print each page's time.
 */
class TenYearHouseholdTimingTest extends TestCase
{
    use RunsOnEngines;

    /** Seconds a page may take. */
    private const LIMIT = 1.5;

    public function test_budget_an_account_and_what_repeats_answer_in_time(): void
    {
        $household = (new TenYearHousehold(now()->toImmutable()))->build();
        $this->assertGreaterThan(9000, $household->transactions);

        $pages = [
            'Budget' => route('budget'),
            'Budget, a category' => route('budget.category', [$household->categories['Food › Groceries'], 'month' => Month::of(now())]),
            'An account' => route('accounts.show', $household->accounts['Everyday card']),
            'An account, all months' => route('accounts.show', [$household->accounts['Everyday checking'], 'month' => 'all', 'page' => 3]),
            'What repeats' => route('recurring.index'),
        ];

        $times = [];

        foreach ($pages as $name => $url) {
            $this->get($url)->assertOk();
            $start = hrtime(true);
            $this->get($url)->assertOk();
            $times[$name] = (hrtime(true) - $start) / 1e9;
        }

        if (getenv('KEEP_TIMINGS') === '1') {
            fwrite(STDERR, "\n".implode("\n", array_map(fn (string $n, float $s): string => sprintf('%-24s %.3f s', $n, $s), array_keys($times), $times))."\n");
        }

        foreach ($times as $name => $seconds) {
            $this->assertLessThan(self::LIMIT, $seconds, sprintf('%s took %.2f s with ten years of history.', $name, $seconds));
        }
    }
}
