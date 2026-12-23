<?php

namespace Tests\Support;

use App\Models\HouseholdPerson;
use App\Models\User;
use App\People\Role;
use Illuminate\Support\Facades\Hash;

/**
 * The fixture's people (HouseholdPeople/people.json) as rows: Dana the owner
 * first, Luis a member, Sam a viewer, and Elena a viewer turned off, each
 * with the same made-up password. For tests with RunsOnEngines.
 */
final class HouseholdRoles
{
    public const PASSWORD = 'a long test password';

    /** @return array{dana: User, luis: User, sam: User, elena: User} */
    public static function make(): array
    {
        $users = [];

        foreach (PermissionsMatrix::people()['people'] as $p) {
            $users[$p['key']] = User::query()->create(['name' => $p['name'], 'email' => $p['sign_in'], 'password' => Hash::make(self::PASSWORD)]);

            if ($p['role'] !== 'owner') {
                HouseholdPerson::query()->create(['user_id' => $users[$p['key']]->id, 'role' => Role::from($p['role']), 'active' => $p['active'], 'added_by' => $users['dana']->id]);
            }
        }

        return $users;
    }

    public static function person(User $user): HouseholdPerson
    {
        return HouseholdPerson::query()->with('user')->where('user_id', $user->id)->sole();
    }
}
