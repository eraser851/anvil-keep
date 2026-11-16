<?php

namespace App\Console\Commands;

use Anvil\Core\Clock;
use App\Balances\Balances;
use App\Support\DateOnly;
use Illuminate\Console\Command;

/**
 * A smoke check of the balances from the command line, until the screens
 * exist: every account's balance at the end of a day (today by default), and
 * Home's totals.
 */
class KeepBalancesCommand extends Command
{
    protected $signature = 'keep:balances {--on= : The day, YYYY-MM-DD (today when left out)}';

    protected $description = "Show each account's balance and Home's totals";

    public function handle(Balances $balances): int
    {
        $day = is_string($this->option('on')) && $this->option('on') !== '' ? DateOnly::text($this->option('on')) : Clock::date();
        $home = $balances->home($day);

        foreach ($home->groups as $group) {
            $this->line(sprintf('%-40s %16s', $group->label, $group->total->format()));

            foreach ($group->accounts as $row) {
                $this->line(sprintf('  %-38s %16s', $row['account']->name, $row['balance']->format()));
            }
        }

        $this->newLine();
        $this->line(sprintf('%-40s %16s', 'Cash', $home->cash->format()));
        $this->line(sprintf('%-40s %16s', 'Credit cards', $home->credit->format()));
        $this->line(sprintf('%-40s %16s', 'What you own less what you owe', $home->net->format()));
        $this->line(sprintf('%-40s %16d', 'Need a category', $home->needCategory));
        $this->line('Balances at the end of '.DateOnly::parse($day)->format('F j, Y').'.');

        return self::SUCCESS;
    }
}
