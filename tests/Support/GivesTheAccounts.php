<?php

namespace Tests\Support;

use App\Accounts\AccountService;
use App\Models\Account;
use App\Models\User;
use App\People\Whose;

/**
 * The people of the household fixture (HouseholdPeople/people.json) and whose
 * each of its accounts is, with the figures of every Whose choice worked out
 * without Keep's code (expected.json).
 */
trait GivesTheAccounts
{
    /** @var array<string, User> */
    private array $users = [];

    /** @param array<string, Account> $accounts by the fixture's keys */
    private function giveTheAccounts(array $accounts): void
    {
        $this->assertSame(0, User::query()->count(), 'The builders make no person of their own.');
        $this->users = HouseholdRoles::make();
        $whose = PermissionsMatrix::people()['whose'];

        foreach ([...$whose['accounts'], ...$whose['investment_accounts']] as $key => $person) {
            if ($person !== null && isset($accounts[$key])) {
                app(AccountService::class)->update($accounts[$key], ['owner_user_id' => $this->users[$person]->id]);
            }
        }
    }

    /** @return array<string, Whose> the six of expected.json, Elena's too, who is in no list */
    private function choices(): array
    {
        $choices = ['everyone' => Whose::everyone(), 'shared' => Whose::shared()];

        foreach ($this->users as $key => $user) {
            $choices[$key] = Whose::person($user->id, $user->name);
        }

        return $choices;
    }

    /** @return array<string, mixed> */
    private function expected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdPeople/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }
}
