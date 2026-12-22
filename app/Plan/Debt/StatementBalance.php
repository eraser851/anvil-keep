<?php

namespace App\Plan\Debt;

use App\Balances\Balances;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use App\Support\Show;
use App\Transactions\TransactionService;

/**
 * "Update to the statement's balance" (Keep 0.4, plan decision X13): for a
 * loan or a card whose interest isn't in its bank files, so its balance in
 * Keep falls by the whole payment. You type the lender's balance and its
 * date; Keep adds ONE transaction for the difference, dated that day, in
 * Bills › Interest and fees, typed by you, with the history saying why.
 * Keep never adds it by itself (as 0.3's W6).
 */
final class StatementBalance
{
    public const PAYEE = 'Update to the statement\'s balance';

    public function __construct(
        private readonly Balances $balances,
        private readonly TransactionService $transactions,
        private readonly InterestAndFees $interestAndFees,
    ) {}

    /**
     * What Keep would add: Keep's balance at the end of the day, the
     * lender's (both minus when owed), and the difference.
     *
     * @param  Money  $owed  the statement's balance owed, as a plus amount
     * @return array{keep: Money, lender: Money, difference: Money}
     */
    public function preview(Account $account, Money $owed, string $date): array
    {
        $this->check($account, $date);
        $keep = $this->balances->on($account, $date) ?? throw new KeepException('Choose a day after the account\'s opening date, '.Show::day($account->opening_date).'.');
        $lender = $owed->negated();

        return ['keep' => $keep, 'lender' => $lender, 'difference' => $lender->minus($keep)];
    }

    /** Add the one transaction for the difference. */
    public function add(Account $account, Money $owed, string $date): Transaction
    {
        return Saving::run(function () use ($account, $owed, $date): Transaction {
            $account->refresh();

            $p = $this->preview($account, $owed, $date);

            if ($p['difference']->isZero()) {
                throw new KeepException('Keep\'s balance on '.Show::day($date).' is already the statement\'s, '.$p['lender']->format().'. There is nothing to add.');
            }

            $category = $this->interestAndFees->ensure();

            return $this->transactions->add(
                $account,
                $date,
                $p['difference'],
                self::PAYEE,
                $category->id,
                'The statement\'s balance on '.Show::shortDay($date).' was '.$p['lender']->format().'; Keep had '.$p['keep']->format().'.',
                ['statement_balance' => $p['lender']->toPlainString(), 'keep_balance' => $p['keep']->toPlainString()],
            );
        });
    }

    private function check(Account $account, string $date): void
    {
        if (! Planner::isDebtKind($account)) {
            throw new KeepException('The statement\'s balance is for a loan or a credit card.');
        }

        if ($account->isArchived()) {
            throw new KeepException($account->name.' is archived. Restore it first.');
        }

        if ($date > DateOnly::today()->format('Y-m-d')) {
            throw new KeepException('Choose the statement\'s date: today or a day before it.');
        }
    }
}
