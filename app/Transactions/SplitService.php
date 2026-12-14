<?php

namespace App\Transactions;

use App\Categories\CategoryService;
use App\History\Action;
use App\History\History;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use App\Support\KeepException;
use Illuminate\Support\Facades\DB;

/**
 * Split transactions (Keep 0.2, plan decision V4, mockup question VM11).
 *
 * - A transaction is split into two or more lines, each with a category (or
 *   none yet), an amount and an optional memo. The lines add up exactly to
 *   the transaction; a line may go the other way (a refund at the till, a
 *   deduction from a paycheck).
 * - A transfer is never split. Imports never split.
 * - A split transaction has no category of its own. Spending, the budget
 *   and Home count each line in its category (App\Balances\Lines).
 * - Changing a split transaction's amount needs its lines rebalanced
 *   (rebalanced() works out the choices, TransactionService::edit() takes
 *   the new lines with the new amount).
 * - Every change is in the history.
 */
final class SplitService
{
    /** Where the difference goes when a split transaction's amount changes (VM11). */
    public const TO_LARGEST = 'largest';

    public const TO_LINE = 'line';

    public const TO_NEW_LINE = 'new';

    public function __construct(private readonly CategoryService $categories) {}

    /**
     * Split a transaction into lines, or change its lines.
     *
     * @param  list<SplitLine>  $lines
     */
    public function split(Transaction $transaction, array $lines, ?string $batch = null): Transaction
    {
        return DB::transaction(function () use ($transaction, $lines, $batch): Transaction {
            $transaction->refresh();
            $this->check($transaction, $lines);

            $before = self::describe($transaction);
            $existing = $transaction->splits()->pluck('category_id')->filter()->all();

            foreach ($lines as $line) {
                // A category already on one of its lines may stay even if it was retired since.
                if ($line->categoryId !== null && ! in_array($line->categoryId, $existing, true)) {
                    $this->categories->forNewUse($line->categoryId);
                }
            }

            $transaction->splits()->delete();

            foreach (array_values($lines) as $i => $line) {
                TransactionSplit::query()->create([
                    'transaction_id' => $transaction->id,
                    'position' => $i + 1,
                    'category_id' => $line->categoryId,
                    'amount_minor' => $line->amount->minor(),
                    'memo' => TransactionService::memo($line->memo),
                ]);
            }

            $transaction->category_id = null;
            $transaction->category_source = null;
            $transaction->category_rule_id = null;
            $transaction->save();
            $transaction->unsetRelation('splits');

            History::record(Action::TRANSACTION_SPLIT, 'transaction', $transaction->id, $before, self::describe($transaction), [
                'account_id' => $transaction->account_id,
                'import_id' => $transaction->import_id,
                'batch' => $batch,
            ]);

            return $transaction;
        });
    }

    /**
     * Undo a split: the lines go, and the transaction takes one category
     * again (by default the largest line's).
     */
    public function unsplit(Transaction $transaction, ?int $categoryId = null, bool $useLargest = true): Transaction
    {
        return DB::transaction(function () use ($transaction, $categoryId, $useLargest): Transaction {
            $transaction->refresh();
            $lines = $transaction->splits()->get();

            if ($lines->isEmpty()) {
                return $transaction;
            }

            $before = self::describe($transaction);

            if ($categoryId === null && $useLargest) {
                $categoryId = $lines->sortByDesc(fn (TransactionSplit $l): int => abs($l->amount_minor))->first()?->category_id;
            }

            $category = $categoryId === null ? null : Category::query()->find($categoryId);
            $transaction->splits()->delete();
            $transaction->category_id = $category?->id;
            $transaction->category_source = $category === null ? null : Transaction::BY_YOU;
            $transaction->save();
            $transaction->unsetRelation('splits');

            History::record(Action::TRANSACTION_UNSPLIT, 'transaction', $transaction->id, $before, self::describe($transaction), [
                'account_id' => $transaction->account_id,
                'import_id' => $transaction->import_id,
            ]);

            return $transaction;
        });
    }

    /**
     * The lines after a split transaction's amount changes, by the choice
     * made (VM11): the difference on the largest line, on a chosen line, or
     * on a new line that needs a category. Nothing is saved.
     *
     * @return list<SplitLine>
     */
    public function rebalanced(Transaction $transaction, Money $newAmount, string $how, ?int $lineIndex = null): array
    {
        $lines = $transaction->splits()->get()->values();

        if ($lines->isEmpty()) {
            throw new KeepException('This transaction is not split.');
        }

        $difference = $newAmount->minus(Money::sum($lines->map(fn (TransactionSplit $l): Money => $l->amount())->all()));
        $result = $lines->map(fn (TransactionSplit $l): SplitLine => new SplitLine($l->category_id, $l->amount(), $l->memo))->all();

        if ($difference->isZero()) {
            return $result;
        }

        if ($how === self::TO_NEW_LINE) {
            $result[] = new SplitLine(null, $difference, null);

            return $result;
        }

        $index = $how === self::TO_LINE && $lineIndex !== null && isset($result[$lineIndex])
            ? $lineIndex
            : self::largest($result);

        $result[$index] = new SplitLine($result[$index]->categoryId, $result[$index]->amount->plus($difference), $result[$index]->memo);

        return $result;
    }

    /**
     * The index of the largest line, by size whatever its direction.
     *
     * @param  list<SplitLine>  $lines
     */
    public static function largest(array $lines): int
    {
        $best = 0;

        foreach ($lines as $i => $line) {
            if ($line->amount->abs()->compareTo($lines[$best]->amount->abs()) > 0) {
                $best = $i;
            }
        }

        return $best;
    }

    /**
     * @param  list<SplitLine>  $lines
     */
    private function check(Transaction $transaction, array $lines): void
    {
        if ($transaction->isTransfer()) {
            throw new KeepException('This is a transfer between your accounts, so it can\'t be split: a transfer takes no category.');
        }

        if ($transaction->isTradeLeg()) {
            throw new KeepException('This is the cash of an investment buy, sale, reinvestment or cash in lieu, so it can\'t be split: it takes no category.');
        }

        if (count($lines) < 2) {
            throw new KeepException('A split needs two lines or more. To give the whole amount one category, undo the split instead.');
        }

        foreach ($lines as $i => $line) {
            if ($line->amount->isZero()) {
                throw new KeepException(sprintf('Line %d has no amount. Enter its amount, or remove the line.', $i + 1));
            }
        }

        $sum = Money::sum(array_map(static fn (SplitLine $l): Money => $l->amount, $lines));
        $total = $transaction->amount();

        if (! $sum->equals($total)) {
            $difference = $total->minus($sum);
            // "Short" when the lines hold less than the transaction, whichever way the money went.
            $short = $total->isNegative() ? $difference->isNegative() : $difference->isPositive();

            throw new KeepException(sprintf(
                'The lines add up to %s, not the transaction\'s %s: %s by %s. Change a line so they add up exactly.',
                $sum->abs()->formatUnsigned(),
                $total->abs()->formatUnsigned(),
                $short ? 'short' : 'over',
                $difference->abs()->formatUnsigned(),
            ));
        }
    }

    /**
     * The transaction's category or lines, for the history, with each
     * category's label at the time.
     *
     * @return array<string, mixed>
     */
    public static function describe(Transaction $transaction): array
    {
        $lines = TransactionSplit::query()->with('category.group')->where('transaction_id', $transaction->id)->orderBy('position')->get();

        if ($lines->isEmpty()) {
            return ['category_id' => $transaction->category_id, 'category' => TransactionService::described($transaction)['category'], 'lines' => []];
        }

        return [
            'category_id' => null,
            'category' => null,
            'lines' => $lines->map(fn (TransactionSplit $l): array => [
                'category_id' => $l->category_id,
                'category' => $l->category?->label(),
                'amount' => $l->amount()->toPlainString(),
                'memo' => $l->memo,
            ])->all(),
        ];
    }
}
