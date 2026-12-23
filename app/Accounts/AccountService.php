<?php

namespace App\Accounts;

use Anvil\Core\Clock;
use App\Balances\Balances;
use App\History\Action;
use App\History\History;
use App\Imports\Ofx\OfxAccountRef;
use App\Models\Account;
use App\Models\AccountOfxId;
use App\Models\DebtPlan;
use App\Models\DebtPlanDebt;
use App\Models\Goal;
use App\Models\PlannedItem;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Money\Money;
use App\People\Whose;
use App\People\WhoseList;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Adding, changing, archiving and deleting accounts (plan item 4).
 *
 * The rules:
 * - Each account has a name, a kind and an opening balance: the balance at
 *   the end of the opening date. Keep adds the transactions after that day.
 * - Only the last four digits of an account number are ever kept.
 * - An account is archived, never deleted, while it holds transactions.
 *   Archived, it is hidden from pickers and lists, and it still counts in
 *   every past total (Keep 0.3, plan decision W3). One that still has a
 *   balance needs the day it closed: it counts in the totals of the days
 *   before, and not from that day (mockup question KM20 asked for a
 *   confirmation; W3 asks for the day instead).
 * - An account is Shared or one person's (Keep 0.7, H6). It says whose money
 *   a page counts, not who may see it: everyone in the household sees every
 *   account.
 */
final class AccountService
{
    public function __construct(private readonly Balances $balances) {}

    public function add(
        string $name,
        AccountKind $kind,
        Money $openingBalance,
        DateTimeInterface|string $openingDate,
        ?string $institution = null,
        ?string $lastFour = null,
        ?bool $taxAdvantaged = null,
        ?int $ownerUserId = null,
    ): Account {
        $values = $this->checked([
            'name' => $name,
            'kind' => $kind,
            'opening_balance_minor' => $openingBalance->minor(),
            'opening_date' => DateOnly::text($openingDate),
            'institution' => $institution,
            'last_four' => $lastFour,
            // Keep 0.5 (Y2): on by default for a retirement account, as for an HSA.
            'tax_advantaged' => $taxAdvantaged ?? $kind->taxAdvantagedByDefault(),
            // Keep 0.7 (H6): null is Shared.
            'owner_user_id' => $ownerUserId,
        ]);

        return DB::transaction(function () use ($values): Account {
            $account = Account::query()->create($values);
            History::record(Action::ACCOUNT_ADDED, 'account', $account->id, null, $this->snapshot($account), ['account_id' => $account->id]);

            return $account;
        });
    }

    /**
     * Change an account's details.
     *
     * An account can change kind and keep its transactions (an HSA kept as
     * "Other" becomes Retirement, Keep 0.5); one that holds investment
     * activity stays one of the investment kinds.
     *
     * @param  array{name?: string, kind?: AccountKind, opening_balance?: Money, opening_date?: DateTimeInterface|string, institution?: string|null, last_four?: string|null, tax_advantaged?: bool, owner_user_id?: int|null}  $changes
     */
    public function update(Account $account, array $changes): Account
    {
        $values = [];

        foreach (['name', 'kind', 'institution', 'last_four', 'tax_advantaged', 'owner_user_id'] as $field) {
            if (array_key_exists($field, $changes)) {
                $values[$field] = $changes[$field];
            }
        }

        if (array_key_exists('opening_balance', $changes)) {
            $values['opening_balance_minor'] = $changes['opening_balance']->minor();
        }

        if (array_key_exists('opening_date', $changes)) {
            $values['opening_date'] = DateOnly::text($changes['opening_date']);
        }

        return Saving::run(function () use ($account, $values): Account {
            // Checked on what the save before this one left, not on what the page was opened with.
            $account->refresh();
            $values = $this->checked($values, $account);

            if (isset($values['kind']) && ! $values['kind']->isInvestment() && $account->kind->isInvestment()) {
                $activity = DB::table('investment_activities')->where('account_id', $account->id)->orWhere('other_account_id', $account->id)->count();

                if ($activity > 0) {
                    throw new KeepException(sprintf(
                        '%s holds %d investment %s, so it stays an investment account (brokerage, retirement, crypto exchange or crypto wallet). Remove its activity first to make it another kind.',
                        $account->name,
                        $activity,
                        $activity === 1 ? 'activity' : 'activities',
                    ));
                }
            }

            if (isset($values['opening_date'])) {
                $earlier = $account->transactions()->where('date', '<=', $values['opening_date'])->count();

                if ($earlier > 0) {
                    throw new KeepException(sprintf(
                        '%d %s on or before %s. The opening balance is the balance at the end of that day, so %s would be counted twice. Choose an earlier day.',
                        $earlier,
                        $earlier === 1 ? 'transaction is' : 'transactions are',
                        DateOnly::parse($values['opening_date'])->format('F j, Y'),
                        $earlier === 1 ? 'it' : 'they',
                    ));
                }
            }

            $before = $this->snapshot($account);
            $account->fill($values)->save();
            $after = $this->snapshot($account);
            $changed = array_keys(array_diff_assoc(array_map('json_encode', $after), array_map('json_encode', $before)));

            if ($changed !== []) {
                History::record(
                    Action::ACCOUNT_EDITED,
                    'account',
                    $account->id,
                    array_intersect_key($before, array_flip($changed)),
                    array_intersect_key($after, array_flip($changed)),
                    ['account_id' => $account->id],
                );
            }

            return $account;
        });
    }

    /**
     * The warning to show before archiving an account that still has a
     * balance, or null when its balance is zero (mockup question KM20).
     */
    public function archiveWarning(Account $account): ?string
    {
        $balance = $this->balances->current($account);

        if ($balance->isZero()) {
            return null;
        }

        return sprintf(
            'It still has a balance. Its balance is %s. Enter the day it closed: it counts in %s up to that day, and is left out from then on.',
            $balance->format(),
            $balance->isNegative() ? 'what you owe' : 'what you own',
        );
    }

    /**
     * Archive an account (Keep 0.3, plan decision W3). Its transactions stay
     * and still count in every past total; it leaves the pickers and lists
     * until it is restored. One with a balance needs the day it closed, on or
     * after its last transaction and no later than today; one with none can
     * be given that day too.
     */
    public function archive(Account $account, DateTimeInterface|string|null $closedOn = null): Account
    {
        return Saving::run(function () use ($account, $closedOn): Account {
            // Its balance and its last transaction are the ones it has now, after any save it waited for.
            $account->refresh();

            if ($account->isArchived()) {
                return $account;
            }

            $warning = $this->archiveWarning($account);
            $closed = $closedOn === null || $closedOn === '' ? null : DateOnly::text($closedOn);

            if ($warning !== null && $closed === null) {
                throw new KeepException($warning);
            }

            if ($closed !== null) {
                $last = Transaction::query()->where('account_id', $account->id)->max('date');
                $last = $last === null ? null : DateOnly::text((string) $last);

                if ($closed <= $account->opening_date->format('Y-m-d') || ($last !== null && $closed < $last)) {
                    throw new KeepException(sprintf(
                        'Enter a day on or after %s, %s.',
                        DateOnly::parse($last ?? $account->opening_date->addDay())->format('F j, Y'),
                        $last === null ? 'the day after its opening date' : 'its last transaction',
                    ));
                }

                if ($closed > Clock::date()) {
                    throw new KeepException('Enter the day it closed: today or earlier.');
                }
            }

            $account->archived_at = Clock::utc();
            $account->closed_on = $closed;
            $account->save();
            History::record(Action::ACCOUNT_ARCHIVED, 'account', $account->id, null, [
                'archived_at' => $account->archived_at->toIso8601String(),
                'closed_on' => $closed,
                'balance' => $this->balances->current($account)->toPlainString(),
            ], ['account_id' => $account->id]);

            return $account;
        });
    }

    public function restore(Account $account): Account
    {
        return Saving::run(function () use ($account): Account {
            $account->refresh();

            if (! $account->isArchived()) {
                return $account;
            }

            $before = ['archived_at' => $account->archived_at->toIso8601String(), 'closed_on' => $account->closed_on?->format('Y-m-d')];
            $account->archived_at = null;
            $account->closed_on = null;
            $account->save();
            History::record(Action::ACCOUNT_RESTORED, 'account', $account->id, $before, null, ['account_id' => $account->id]);

            return $account;
        });
    }

    /** Delete an account that has never held a transaction. */
    public function delete(Account $account): void
    {
        Saving::run(function () use ($account): void {
            // What it holds is counted once no other save is under way: one may just have put something in it.
            $account->refresh();

            $count = $account->transactions()->count();

            if ($count > 0) {
                throw new KeepException(sprintf(
                    "%s holds %d %s, so it can't be deleted. Archive it instead: its transactions stay, and you can restore it at any time.",
                    $account->name,
                    $count,
                    $count === 1 ? 'transaction' : 'transactions',
                ));
            }

            // Investment activity keeps its account (Keep 0.5), even one with no cash, such as a wallet's.
            $activity = DB::table('investment_activities')->where('account_id', $account->id)->orWhere('other_account_id', $account->id)->count();

            if ($activity > 0) {
                throw new KeepException(sprintf(
                    "%s holds %d investment %s, so it can't be deleted. Archive it instead, or remove its activity first.",
                    $account->name,
                    $activity,
                    $activity === 1 ? 'activity' : 'activities',
                ));
            }

            // A debt plan keeps its debts' accounts (Keep 0.4): the plan's snapshot names them.
            $plan = DebtPlan::query()->whereIn('id', DebtPlanDebt::query()->where('account_id', $account->id)->select('debt_plan_id'))->orderByDesc('id')->value('name');

            if ($plan !== null) {
                throw new KeepException(sprintf(
                    "%s is in a debt plan (%s), so it can't be deleted. Archive it instead: the plan and its schedule stay.",
                    $account->name,
                    $plan,
                ));
            }

            // A goal whose money is in it keeps it (Keep 0.4, X2): the database refuses to delete
            // an account a goal names, so Keep says so first, and what to do instead.
            $goal = Goal::query()->where('account_id', $account->id)->orderBy('id')->value('name');

            if ($goal !== null) {
                throw new KeepException(sprintf(
                    "%s holds the money of a goal (%s), so it can't be deleted. Archive it instead: the goal stays and says the account is archived. Or change or delete the goal first.",
                    $account->name,
                    $goal,
                ));
            }

            // So does a one-time expected item in it or into it (Keep 0.4, X9).
            $item = PlannedItem::query()->where('account_id', $account->id)->orWhere('transfer_account_id', $account->id)->orderBy('date')->orderBy('id')->first(['name', 'date']);

            if ($item !== null) {
                throw new KeepException(sprintf(
                    "%s has a one-time expected item (%s, %s), so it can't be deleted. Delete the item in Budget › Bills first, or archive the account instead.",
                    $account->name,
                    $item->name,
                    $item->date->format('M j, Y'),
                ));
            }

            $snapshot = $this->snapshot($account);
            $id = $account->id;
            // A reconciliation started on an account with nothing in it goes with it (Keep 0.3).
            Reconciliation::query()->where('account_id', $id)->delete();
            $account->delete();
            History::record(Action::ACCOUNT_DELETED, 'account', $id, $snapshot, null, ['account_id' => $id]);
        });
    }

    /**
     * Remember the bank ids of an account in an OFX or QFX file for this
     * account, so the next file from it is matched without asking (KM11).
     * Ids remembered for another account move to this one.
     */
    public function rememberOfxIds(Account $account, OfxAccountRef $ref): AccountOfxId
    {
        return Saving::run(function () use ($account, $ref): AccountOfxId {
            $existing = AccountOfxId::query()->where('account_key', $ref->key())->first();
            $before = $existing === null ? null : ['account_id' => $existing->account_id];

            $ids = $existing ?? new AccountOfxId(['account_key' => $ref->key()]);
            $ids->fill([
                'account_id' => $account->id,
                'institution_id' => $ref->institutionId,
                'institution_name' => $ref->institutionName,
                'last_four' => $ref->lastFour(),
                'statement_kind' => $ref->statementKind,
                'remembered_at' => Clock::utc(),
            ])->save();

            History::record(Action::ACCOUNT_IDS_REMEMBERED, 'account', $account->id, $before, [
                'institution_id' => $ref->institutionId,
                'last_four' => $ref->lastFour(),
                'statement_kind' => $ref->statementKind,
            ], ['account_id' => $account->id]);

            return $ids;
        });
    }

    /** Forget every bank id remembered for an account. Returns how many sets were forgotten. */
    public function forgetOfxIds(Account $account): int
    {
        return Saving::run(function () use ($account): int {
            $ids = $account->ofxIds()->get();

            foreach ($ids as $set) {
                History::record(Action::ACCOUNT_IDS_FORGOTTEN, 'account', $account->id, [
                    'institution_id' => $set->institution_id,
                    'last_four' => $set->last_four,
                ], null, ['account_id' => $account->id]);
                $set->delete();
            }

            return $ids->count();
        });
    }

    /**
     * Check and tidy the fields, with the reason for anything refused.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function checked(array $values, ?Account $account = null): array
    {
        if (array_key_exists('name', $values)) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $values['name']));

            if ($name === '') {
                throw new KeepException('Give the account a name.');
            }

            if (mb_strlen($name) > 100) {
                throw new KeepException('Keep the name to 100 characters.');
            }

            $taken = Account::query()
                ->when($account !== null, fn ($query) => $query->whereKeyNot($account->id))
                ->get(['id', 'name'])
                ->contains(fn (Account $other): bool => mb_strtolower($other->name) === mb_strtolower($name));

            if ($taken) {
                throw new KeepException("You already have an account called {$name}.");
            }

            $values['name'] = $name;
        }

        if (array_key_exists('institution', $values)) {
            $institution = trim((string) $values['institution']);

            if (mb_strlen($institution) > 100) {
                throw new KeepException('Keep the bank or card company to 100 characters.');
            }

            $values['institution'] = $institution === '' ? null : $institution;
        }

        if (array_key_exists('last_four', $values)) {
            $lastFour = trim((string) $values['last_four']);

            if ($lastFour !== '' && preg_match('/^\d{4}$/', $lastFour) !== 1) {
                throw new KeepException('Enter only the last four digits. Keep never asks for a full account number.');
            }

            $values['last_four'] = $lastFour === '' ? null : $lastFour;
        }

        // The tick is an investment account's (Keep 0.5, Y2): any other kind is never tax-advantaged.
        $kind = $values['kind'] ?? $account?->kind;

        if (array_key_exists('tax_advantaged', $values) || array_key_exists('kind', $values)) {
            $values['tax_advantaged'] = $kind instanceof AccountKind && $kind->isInvestment()
                && (bool) ($values['tax_advantaged'] ?? $account?->tax_advantaged ?? false);
        }

        // Keep 0.7 (H6): Shared, or someone who can sign in; whoever has it already may keep it.
        if (isset($values['owner_user_id'])) {
            $ids = array_map(static fn (Whose $w): ?int => $w->userId, app(WhoseList::class)->forAccount($account));

            if (! in_array($values['owner_user_id'], $ids, true)) {
                throw new KeepException('Choose Shared or one of the household\'s people who can sign in.');
            }
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function snapshot(Account $account): array
    {
        return [
            'name' => $account->name,
            'kind' => $account->kind->value,
            'opening_balance' => $account->openingBalance()->toPlainString(),
            'opening_date' => $account->opening_date->format('Y-m-d'),
            'institution' => $account->institution,
            'last_four' => $account->last_four,
            'tax_advantaged' => (bool) $account->tax_advantaged,
            'owner_user_id' => $account->owner_user_id,
        ];
    }

    /** Whether an account has any transactions. */
    public function isEmpty(Account $account): bool
    {
        return ! Transaction::query()->where('account_id', $account->id)->exists();
    }
}
