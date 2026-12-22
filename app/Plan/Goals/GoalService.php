<?php

namespace App\Plan\Goals;

use App\Accounts\AccountKind;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Goal;
use App\Models\GoalEntry;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use Illuminate\Support\Facades\DB;

/**
 * Adding and changing savings goals and their entries (Keep 0.4, X2 to X4).
 * Every change is in the activity history.
 *
 * - Where the money is is one of three: a whole account (that account can
 *   be whole for one goal only, and then holds no earmarks), earmarks inside
 *   an account (several goals can share one), or by hand with no account.
 * - One goal at most is the emergency fund; only its target can be a number
 *   of months of essential spending.
 * - "Reached" is set by a person only, never by Keep.
 */
final class GoalService
{
    /**
     * @param  array{name: string, target: Money|null, target_months?: int|null, target_date?: string|null, money: string, account_id?: int|null, is_emergency?: bool, starts_on?: string|null}  $values
     */
    public function add(array $values): Goal
    {
        return DB::transaction(function () use ($values): Goal {
            $goal = new Goal(['status' => Goal::ACTIVE, 'position' => (int) Goal::query()->max('position') + 1]);
            $this->fill($goal, $values);
            $goal->save();
            History::record(Action::GOAL_ADDED, 'goal', $goal->id, null, $goal->snapshot());

            return $goal;
        });
    }

    /** @param  array<string, mixed>  $values  as add() */
    public function update(Goal $goal, array $values): Goal
    {
        return Saving::run(function () use ($goal, $values): Goal {
            $goal->refresh();

            $before = $goal->snapshot();
            $this->fill($goal, $values);
            $goal->save();
            $after = $goal->snapshot();
            $changed = array_keys(array_filter($after, static fn ($v, $k): bool => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH));

            if ($changed !== []) {
                History::record(Action::GOAL_EDITED, 'goal', $goal->id, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
            }

            return $goal;
        });
    }

    /** Active, reached or archived: a person's choice only. */
    public function setStatus(Goal $goal, string $status): Goal
    {
        if (! in_array($status, [Goal::ACTIVE, Goal::REACHED, Goal::ARCHIVED], true)) {
            throw new KeepException('Choose active, reached or archived.');
        }

        return Saving::run(function () use ($goal, $status): Goal {
            $goal->refresh();

            if ($goal->status !== $status) {
                $before = $goal->status;
                $goal->status = $status;
                $goal->save();
                History::record(Action::GOAL_STATUS, 'goal', $goal->id, ['status' => $before], ['status' => $status]);
            }

            return $goal;
        });
    }

    public function delete(Goal $goal): void
    {
        Saving::run(function () use ($goal): void {
            $goal->refresh();

            $before = $goal->snapshot();
            $id = $goal->id;
            $goal->delete();
            History::record(Action::GOAL_DELETED, 'goal', $id, $before, null);
        });
    }

    /** An entry: plus sets money aside, minus takes it back; it may name the transfer that moved the money. */
    public function addEntry(Goal $goal, string $date, Money $amount, ?string $memo = null, ?Transaction $transfer = null): GoalEntry
    {
        if ($goal->isWhole()) {
            throw new KeepException('A goal that is a whole account holds its balance: it has no entries.');
        }

        if ($amount->isZero()) {
            throw new KeepException('Enter the amount, more than zero, or minus to take money back.');
        }

        if ($transfer !== null && ($transfer->transfer_peer_id === null || $goal->account_id === null || (int) $transfer->account_id !== $goal->account_id)) {
            throw new KeepException('Choose a transfer into '.($goal->account->name ?? 'its account').'.');
        }

        $entry = GoalEntry::query()->create([
            'goal_id' => $goal->id,
            'date' => DateOnly::text($date),
            'amount_minor' => $amount->minor(),
            'memo' => $memo === null || trim($memo) === '' ? null : mb_substr(trim($memo), 0, 255),
            'transaction_id' => $transfer?->id,
        ]);
        History::record(Action::GOAL_ENTRY_ADDED, 'goal', $goal->id, null, ['date' => $entry->date->format('Y-m-d'), 'amount' => $amount->toPlainString(), 'memo' => $entry->memo, 'transaction_id' => $entry->transaction_id]);

        return $entry;
    }

    public function deleteEntry(GoalEntry $entry): void
    {
        Saving::run(function () use ($entry): void {
            $entry->refresh();

            $before = ['date' => $entry->date->format('Y-m-d'), 'amount' => $entry->amount()->toPlainString(), 'memo' => $entry->memo, 'transaction_id' => $entry->transaction_id];
            $goalId = $entry->goal_id;
            $entry->delete();
            History::record(Action::GOAL_ENTRY_DELETED, 'goal', $goalId, $before, null);
        });
    }

    /** @param  array<string, mixed>  $values */
    private function fill(Goal $goal, array $values): void
    {
        $name = trim((string) ($values['name'] ?? ''));

        if ($name === '') {
            throw new KeepException('Enter a name for the goal, such as "Trip" or "New laptop".');
        }

        $money = (string) ($values['money'] ?? '');

        if (! in_array($money, [Goal::WHOLE, Goal::EARMARK, Goal::BY_HAND], true)) {
            throw new KeepException('Choose where its money is.');
        }

        $emergency = (bool) ($values['is_emergency'] ?? false);
        $target = $values['target'] ?? null;
        $months = $values['target_months'] ?? null;

        if ($target !== null && ! $target instanceof Money) {
            throw new KeepException('Enter the target amount.');
        }

        if ($target !== null && ! $target->isPositive()) {
            throw new KeepException('Enter a target amount above zero.');
        }

        if (! $emergency) {
            $months = null;

            if ($target === null) {
                throw new KeepException('Enter the target amount.');
            }
        }

        if ($months !== null && ($months < 1 || $months > 99)) {
            throw new KeepException('Enter a whole number of months, from 1 to 99.');
        }

        if ($emergency) {
            $other = Goal::query()->where('is_emergency', true)->where('status', '!=', Goal::ARCHIVED)->when($goal->exists, fn ($q) => $q->whereKeyNot($goal->id))->first();

            if ($other !== null) {
                throw new KeepException("{$other->name} is already the emergency fund. One goal at most can be.");
            }
        }

        $accountId = $money === Goal::BY_HAND ? null : ($values['account_id'] ?? null);
        $account = null;

        if ($money !== Goal::BY_HAND) {
            $account = Account::query()->find($accountId) ?? throw new KeepException('Choose the account its money is in.');

            if ($account->isArchived() && ($goal->account_id !== $account->id)) {
                throw new KeepException("{$account->name} is archived. Choose an account in use.");
            }

            if (in_array($account->kind, [AccountKind::Credit, AccountKind::Loan], true)) {
                throw new KeepException("{$account->name} is money you owe. Choose an account that holds money.");
            }

            $others = Goal::query()->where('account_id', $account->id)->where('status', '!=', Goal::ARCHIVED)->when($goal->exists, fn ($q) => $q->whereKeyNot($goal->id));

            if ($money === Goal::WHOLE && (clone $others)->exists()) {
                throw new KeepException("{$account->name} already holds another goal's money. A whole account serves one goal only.");
            }

            if ($money === Goal::EARMARK && (clone $others)->where('money', Goal::WHOLE)->exists()) {
                throw new KeepException("{$account->name} is a whole goal's account, so it holds no earmarks.");
            }
        }

        if ($goal->exists && $goal->money !== $money && GoalEntry::query()->where('goal_id', $goal->id)->exists() && $money === Goal::WHOLE) {
            throw new KeepException('This goal has entries. Remove them before it becomes a whole account.');
        }

        $targetDate = $values['target_date'] ?? null;
        $starts = $values['starts_on'] ?? null;

        $goal->fill([
            'name' => mb_substr($name, 0, 100),
            'target_minor' => $target?->minor(),
            'target_months' => $months,
            'target_date' => $targetDate === null || $targetDate === '' ? null : DateOnly::text($targetDate),
            'money' => $money,
            'account_id' => $account?->id,
            'is_emergency' => $emergency,
            'starts_on' => $starts === null || $starts === '' ? ($goal->starts_on?->format('Y-m-d') ?? DateOnly::today()->format('Y-m-d')) : DateOnly::text($starts),
        ]);
    }
}
