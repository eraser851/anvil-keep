<?php

namespace App\People;

use App\Models\Account;
use App\Models\HouseholdPerson;
use App\Models\User;

/**
 * The choices of "Whose" (Keep 0.7, plan section B, H6): Everyone, Shared,
 * then the owner and the household's people in the order they were added.
 * Someone turned off or removed is left out unless an account is still
 * theirs: left out then, the parts would no longer add up to Everyone.
 */
final class WhoseList
{
    /** @return list<Whose> */
    public function all(): array
    {
        $holders = Account::query()->whereNotNull('owner_user_id')->distinct()->pluck('owner_user_id')->map(static fn ($id): int => (int) $id)->all();

        return [Whose::everyone(), Whose::shared(), ...$this->people($holders)];
    }

    /**
     * Who an account can be given to: Shared, everyone who may sign in, and
     * whoever has it now.
     *
     * @return list<Whose>
     */
    public function forAccount(?Account $account = null): array
    {
        return [Whose::shared(), ...$this->people($account?->owner_user_id === null ? [] : [$account->owner_user_id])];
    }

    /** Whether there is anything to choose: a household of one sees no "Whose" at all. */
    public function offered(): bool
    {
        return count($this->all()) > 3;
    }

    /** The choice a page was asked for; anything that isn't one is Everyone. */
    public function find(?string $key): Whose
    {
        foreach ($this->all() as $whose) {
            if ($whose->key === $key) {
                return $whose;
            }
        }

        return Whose::everyone();
    }

    /**
     * @param  list<int>  $holders  user ids to list whatever became of them
     * @return list<Whose>
     */
    private function people(array $holders): array
    {
        $names = User::query()->pluck('name', 'id')->all();
        // The owner is the first account (Owner::is), and has no row of household_people.
        $ids = $names === [] ? [] : [min(array_keys($names))];

        foreach (HouseholdPerson::query()->orderBy('id')->get() as $person) {
            if ($person->maySignIn() || in_array($person->user_id, $holders, true)) {
                $ids[] = $person->user_id;
            }
        }

        // An account whose person is no row here (data brought in by hand) still has to be counted somewhere.
        $ids = array_values(array_unique([...$ids, ...$holders]));

        return array_map(static fn (int $id): Whose => Whose::person($id, $names[$id] ?? "Person {$id}"), $ids);
    }
}
