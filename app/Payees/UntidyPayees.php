<?php

namespace App\Payees;

use App\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * The payees Imports offers to tidy (Keep 0.2, plan decision V5): existing
 * ones change only when someone asks.
 */
final class UntidyPayees
{
    /**
     * Transactions whose payee is still the bank's text, and whose tidy name differs.
     *
     * @return Collection<int, Transaction>
     */
    public function all(): Collection
    {
        return Transaction::query()
            ->whereNotNull('bank_text')
            ->whereColumn('payee', 'bank_text')
            ->where(fn ($q) => $q->whereNull('payee_source')->orWhere('payee_source', Transaction::BY_BANK))
            ->orderBy('id')
            ->get()
            ->filter(function (Transaction $t): bool {
                $tidy = TidyNames::tidy((string) $t->bank_text);

                return $tidy !== '' && $tidy !== $t->payee;
            })
            ->values();
    }
}
