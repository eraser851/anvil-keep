<?php

namespace App\Console\Commands;

use Anvil\Core\Clock;
use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Categories\CategoryService;
use App\Money\AmountEntry;
use App\Support\KeepException;
use Illuminate\Console\Command;

/**
 * Add an account from the command line (a smoke check until the screens
 * exist). The first account also adds the starter categories.
 */
class KeepAccountAddCommand extends Command
{
    protected $signature = 'keep:account:add
        {name : The account\'s name}
        {--kind=checking : checking, savings, credit, cash, loan, other, brokerage, retirement, crypto_exchange or crypto_wallet}
        {--opening=0 : The opening balance (a minus amount, or --owed, for money owed)}
        {--owed : The opening balance is owed (a card or a loan)}
        {--on= : The opening date, YYYY-MM-DD (today when left out)}
        {--institution= : The bank or card company}
        {--last-four= : The last four digits of the account number}';

    protected $description = 'Add an account';

    public function handle(AccountService $accounts, CategoryService $categories): int
    {
        try {
            $kind = AccountKind::tryFrom((string) $this->option('kind')) ?? throw new KeepException('The kind must be checking, savings, credit, cash, loan, other, brokerage, retirement, crypto_exchange or crypto_wallet.');
            $account = $accounts->add(
                (string) $this->argument('name'),
                $kind,
                AmountEntry::balance((string) $this->option('opening'), (bool) $this->option('owed')),
                is_string($this->option('on')) && $this->option('on') !== '' ? $this->option('on') : Clock::date(),
                $this->option('institution'),
                $this->option('last-four'),
            );
        } catch (KeepException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $added = $categories->installStarterSet();
        $this->info(sprintf('Added %s (id %d), opening balance %s at the end of %s.', $account->name, $account->id, $account->openingBalance()->format(), $account->opening_date->format('F j, Y')));

        if ($added > 0) {
            $this->line("Added the {$added} starter categories.");
        }

        return self::SUCCESS;
    }
}
