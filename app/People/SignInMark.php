<?php

namespace App\People;

use App\Models\HouseholdPerson;
use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * Ties a session to the password it was signed in with, so that a new
 * one-time code, a chosen password or being turned off ends every other
 * session of that person, whatever keeps the sessions. (Where the database
 * keeps them, their rows are deleted as well: App\People\People.)
 *
 * What is kept is a keyed digest of the stored hash, never a password.
 */
final class SignInMark
{
    private const KEY = 'household.signed_in_with';

    public static function put(Session $session, User $user): void
    {
        $session->put(self::KEY, ['user' => $user->id, 'with' => self::of($user)]);
    }

    /**
     * Whether this session was signed in with the password the person has now.
     * One with no mark is from before 0.7 and takes one; but never while a
     * one-time code waits, which such a session can't have been signed in with.
     */
    public static function holds(Session $session, User $user, HouseholdPerson $person): bool
    {
        $mark = $session->get(self::KEY);

        if (is_array($mark) && ($mark['user'] ?? null) === $user->id && is_string($mark['with'] ?? null)) {
            return hash_equals(self::of($user), $mark['with']);
        }

        if ($person->must_choose_password) {
            return false;
        }

        self::put($session, $user);

        return true;
    }

    private static function of(User $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), 'anvil-keep/sign-in-mark/v1|'.config('app.key'));
    }
}
