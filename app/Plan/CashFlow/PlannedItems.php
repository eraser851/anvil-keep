<?php

namespace App\Plan\CashFlow;

use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Category;
use App\Models\PlannedItem;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One-time expected items (Keep 0.4, X9): a date, an account, an amount in
 * or out, a name, optionally a category or the account a transfer goes to.
 * Counted in cash flow on its date until it is linked to the transaction
 * that paid it; then it is done and leaves the projection. Every change is in
 * the activity history.
 */
final class PlannedItems
{
    /** @return Collection<int, PlannedItem> every one, those not done first, by date */
    public function all(): Collection
    {
        return PlannedItem::query()->with(['account', 'category.group', 'transferAccount', 'transaction'])
            ->orderByRaw('case when transaction_id is null then 0 else 1 end')->orderBy('date')->orderBy('id')->get();
    }

    /**
     * @param  array{date: string, account_id: int, amount: Money, name: string, category_id?: int|null, transfer_account_id?: int|null}  $values  amount signed: minus is money out
     */
    public function add(array $values): PlannedItem
    {
        return DB::transaction(function () use ($values): PlannedItem {
            $item = new PlannedItem;
            $this->fill($item, $values);
            $item->save();
            History::record(Action::PLANNED_ADDED, 'planned_item', $item->id, null, $item->snapshot());

            return $item;
        });
    }

    /** @param  array<string, mixed>  $values  as add() */
    public function update(PlannedItem $item, array $values): PlannedItem
    {
        return Saving::run(function () use ($item, $values): PlannedItem {
            $item->refresh();

            $before = $item->snapshot();
            $this->fill($item, $values);
            $item->save();
            $after = $item->snapshot();

            if ($after !== $before) {
                History::record(Action::PLANNED_EDITED, 'planned_item', $item->id, $before, $after);
            }

            return $item;
        });
    }

    /** Link the transaction that paid it (done), or none (expected again). */
    public function link(PlannedItem $item, ?Transaction $transaction): PlannedItem
    {
        return Saving::run(function () use ($item, $transaction): PlannedItem {
            $item->refresh();

            if ($transaction !== null) {
                $transaction->refresh();

                if ((int) $transaction->account_id !== $item->account_id) {
                    throw new KeepException("Choose a transaction in {$item->account->name}.");
                }

                if (($transaction->amount_minor < 0) !== ($item->amount_minor < 0)) {
                    throw new KeepException($item->amount_minor < 0 ? 'Choose money out.' : 'Choose money in.');
                }

                if (PlannedItem::query()->where('transaction_id', $transaction->id)->whereKeyNot($item->id)->exists()) {
                    throw new KeepException('That transaction already pays another one-time item.');
                }
            }

            $before = $item->transaction_id;
            $item->transaction_id = $transaction?->id;
            $item->save();
            History::record(Action::PLANNED_LINKED, 'planned_item', $item->id, ['transaction_id' => $before], ['transaction_id' => $item->transaction_id]);

            return $item;
        });
    }

    public function delete(PlannedItem $item): void
    {
        Saving::run(function () use ($item): void {
            $item->refresh();

            $before = $item->snapshot();
            $id = $item->id;
            $item->delete();
            History::record(Action::PLANNED_DELETED, 'planned_item', $id, $before, null);
        });
    }

    /** @param  array<string, mixed>  $values */
    private function fill(PlannedItem $item, array $values): void
    {
        $name = trim((string) ($values['name'] ?? ''));

        if ($name === '') {
            throw new KeepException('Enter a name for it, such as "Car registration".');
        }

        $account = Account::query()->find($values['account_id'] ?? null) ?? throw new KeepException('Choose the account it is paid from or into.');

        if ($account->isArchived() && $item->account_id !== $account->id) {
            throw new KeepException("{$account->name} is archived. Choose an account in use.");
        }

        $amount = $values['amount'] ?? null;

        if (! $amount instanceof Money || $amount->isZero()) {
            throw new KeepException('Enter the amount, more than zero.');
        }

        $date = $values['date'] ?? null;

        if ($date === null || $date === '') {
            throw new KeepException('Choose the date it is expected.');
        }

        $transferId = $values['transfer_account_id'] ?? null;
        $categoryId = $values['category_id'] ?? null;

        if ($transferId !== null) {
            if ((int) $transferId === $account->id) {
                throw new KeepException('A transfer goes to another account.');
            }

            Account::query()->findOrFail($transferId);
            $categoryId = null;
        }

        if ($categoryId !== null && Category::query()->find($categoryId) === null) {
            throw new KeepException('That category no longer exists. Choose another.');
        }

        $item->fill([
            'date' => DateOnly::text($date),
            'account_id' => $account->id,
            'amount_minor' => $amount->minor(),
            'name' => mb_substr($name, 0, 100),
            'category_id' => $categoryId === null ? null : (int) $categoryId,
            'transfer_account_id' => $transferId === null ? null : (int) $transferId,
        ]);
    }
}
