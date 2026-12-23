<?php

namespace App\Transactions;

use App\Balances\Balances;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\People\Whose;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Spending's list of transactions (plan item 9), newest first, filtered by
 * account, category, month and search.
 *
 * Across all accounts a transfer shows once, as the side the money left
 * (mockup question KM1); filtered to one account, each side is its own row.
 * Archived accounts' transactions are listed too, so a month's list adds up
 * to its totals (Keep 0.3, plan decision W3).
 *
 * A search matches letters whatever their case, accented ones too, on every
 * engine (on SQLite through Keep's own lower(); see AppServiceProvider). "Needs a category"
 * finds the transactions with no category that are not transfers, and split
 * ones with a line that has none; a category finds split transactions by
 * their lines too. Keep 0.6 adds a tax tag filter: a tag, on the transaction
 * or one of its lines, or "No tag". Keep 0.7 adds whose accounts are counted.
 */
final class TransactionList
{
    /** The category filter for transactions that need a category. */
    public const NEEDS_CATEGORY = 'none';

    /** The tax tag filter for transactions with no tag (Keep 0.6). */
    public const NO_TAG = 'none';

    /**
     * @param  int|string|null  $category  a category id, "none" for those that need one, or null for all
     * @param  string|null  $search  part of the payee, the bank's text or the memo, or an amount ("64.00")
     * @return array{rows: Collection<int, Transaction>, total: int}
     */
    public function find(
        ?int $year = null,
        ?int $month = null,
        ?int $accountId = null,
        int|string|null $category = null,
        ?string $search = null,
        int $limit = 30,
        int $offset = 0,
        ?int $ruleId = null,
        int|string|null $tag = null,
        ?Whose $whose = null,
    ): array {
        $query = $this->query($year, $month, $accountId, $category, $search, $ruleId, tag: $tag, whose: $whose);
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('date')->orderByDesc('id')->offset($offset)->limit($limit)->get();

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * The list's filters as a query, not ordered. With both sides, a transfer
     * across all accounts is two rows, one in each account (the export, Keep
     * 0.3, W7); the list shows it once.
     *
     * @param  int|string|null  $category  a category id, "none", or null for all
     * @return Builder<Transaction>
     */
    public function query(
        ?int $year = null,
        ?int $month = null,
        ?int $accountId = null,
        int|string|null $category = null,
        ?string $search = null,
        ?int $ruleId = null,
        bool $bothSides = false,
        int|string|null $tag = null,
        ?Whose $whose = null,
    ): Builder {
        $query = Transaction::query()->with(['account', 'category.group', 'peer.account', 'splits.category.group', 'tagLinks.tag', 'splits.tagLinks.tag']);

        // Keep 0.6: a tax tag (on the transaction or on one of its lines), or no tag at all.
        if ($tag === self::NO_TAG) {
            $query->whereDoesntHave('tagLinks')->whereDoesntHave('splits.tagLinks');
        } elseif ($tag !== null) {
            $id = (int) $tag;
            $query->where(fn (Builder $q) => $q->whereHas('tagLinks', fn (Builder $l) => $l->where('tax_tag_id', $id))
                ->orWhereHas('splits.tagLinks', fn (Builder $l) => $l->where('tax_tag_id', $id)));
        }

        if ($year !== null && $month !== null) {
            $query->whereBetween('date', Balances::month($year, $month));
        }

        $whose ??= Whose::everyone();
        $whose->rows($query);

        if ($accountId !== null) {
            $query->where('account_id', $accountId);
        } elseif (! $bothSides) {
            $query->where(function (Builder $q) use ($whose): void {
                $q->whereNull('transfer_peer_id')->orWhere('amount_minor', '<', 0);

                // Keep 0.7: money in from an account that isn't in the choice shows here, as its other half does there.
                if (! $whose->isEveryone()) {
                    $q->orWhereNotIn('transfer_peer_id', $whose->rows(Transaction::query())->select('id'));
                }
            });
        }

        if ($category === self::NEEDS_CATEGORY) {
            $query->needingCategory();
        } elseif ($category !== null) {
            // A split transaction is found by any of its lines' categories.
            $id = (int) $category;
            $query->where(fn (Builder $q) => $q->where('category_id', $id)->orWhereHas('splits', fn (Builder $lines) => $lines->where('category_id', $id)));
        }

        // What a rule set (Spending › Rules, "See them").
        if ($ruleId !== null) {
            $query->where(fn (Builder $q) => $q->where('payee_rule_id', $ruleId)->orWhere('category_rule_id', $ruleId)->orWhere('transfer_rule_id', $ruleId));
        }

        $search = trim((string) $search);

        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                // A "%" or "_" typed in the search acts as a wildcard on every engine alike.
                $like = '%'.mb_strtolower($search).'%';
                $q->whereRaw('lower(payee) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(bank_text, \'\')) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(memo, \'\')) like ?', [$like]);

                try {
                    $amount = AmountParser::parse($search);

                    if (! $amount->isZero()) {
                        $q->orWhereIn('amount_minor', [$amount->abs()->minor(), -$amount->abs()->minor()]);
                    }
                } catch (AmountException) {
                    // Not an amount: the text search above is the whole search.
                }
            });
        }

        return $query;
    }
}
