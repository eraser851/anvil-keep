<?php

namespace App\People;

use Anvil\Core\Clock;
use Anvil\Platform\Support\Owner;
use App\History\Action;
use App\History\History;
use App\Models\HouseholdPerson;
use App\Models\User;
use App\Support\KeepException;
use App\Support\Saving;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The household's people (Keep 0.7, plan section B, H2 to H4): who may do
 * what, adding a person with a one-time code, their first sign-in, and
 * turning them off, on again, or removing them.
 *
 * The routes decide who may call what (App\Http\Middleware\RefusesByRole);
 * every method here that changes something is the owner's, but for
 * choosePassword(), which is the person's own.
 *
 * Nobody is ever deleted: a history entry keeps its person.
 */
final class People
{
    /** How long a one-time code works. */
    public const CODE_HOURS = 48;

    /** The shortest password, the same as the owner's at setup. */
    public const MIN_PASSWORD = 12;

    /** The longest, in bytes: what bcrypt reads, as at setup. */
    public const MAX_PASSWORD_BYTES = 72;

    public const MAX_NAME = 120;

    public const MAX_SIGN_IN_NAME = 190;

    /**
     * What this person may do, or null for someone who may not use Keep: not
     * signed in, turned off, removed, or an account that is none of the
     * household's people.
     */
    public function role(?Authenticatable $user): ?Role
    {
        if ($user === null) {
            return null;
        }

        if (Owner::is($user)) {
            return Role::Owner;
        }

        $person = $this->person($user);

        if ($person !== null) {
            return $person->maySignIn() ? $person->role : null;
        }

        // Someone signed in is always a row of "users". With no row at all there is no household yet, and
        // nobody to be kept from anything (the tests of pages that need no database are the one such case).
        return Schema::hasTable('users') && DB::table('users')->exists() ? null : Role::Owner;
    }

    /** The account made at setup, or null before there is one. */
    public function owner(): ?User
    {
        return User::query()->orderBy('id')->first();
    }

    /**
     * Who a person can ask for a change they may not make: the owner, then
     * the members who have a password of their own (the owner alone for what only the owner may do).
     *
     * @return list<string>
     */
    public function whoToAsk(bool $onlyOwner = false): array
    {
        $members = $onlyOwner ? [] : HouseholdPerson::query()->with('user')->orderBy('id')->get()
            ->filter(static fn (HouseholdPerson $p): bool => $p->maySignIn() && ! $p->must_choose_password && $p->role->mayChange())
            ->map(static fn (HouseholdPerson $p): string => $p->user->name)->all();

        return array_values(array_filter([$this->owner()?->name, ...$members]));
    }

    /** The person's row, or null for the owner and for an account that is none of the household's. */
    public function person(Authenticatable $user): ?HouseholdPerson
    {
        try {
            return HouseholdPerson::query()->where('user_id', $user->getAuthIdentifier())->first();
        } catch (QueryException $e) {
            // The new version's files before its migrations have run: only the owner gets in until then.
            if (Schema::hasTable('household_people')) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * Add a person, with a one-time code to hand them. The code is returned
     * once and kept only as the hash of their password.
     *
     * @return array{0: HouseholdPerson, 1: OneTimeCode}
     *
     * @throws KeepException the name or the sign-in name can't be used, with the reason to show
     */
    public function add(string $name, string $signInName, Role $role): array
    {
        self::assertGiven($role);
        $name = self::name($name);
        $signInName = self::signInName($signInName);
        $code = $this->freshCode();
        $hash = Hash::make($code->plain());

        $person = Saving::run(static function () use ($name, $signInName, $role, $code, $hash): HouseholdPerson {
            $taken = User::query()->where('email', $signInName)->first();

            if ($taken !== null) {
                throw new KeepException("{$taken->name} already signs in as {$taken->email}. Choose another.");
            }

            $user = User::query()->create(['name' => $name, 'email' => $signInName, 'password' => $hash]);
            $person = HouseholdPerson::query()->create([
                'user_id' => $user->id,
                'role' => $role,
                'active' => true,
                'code_expires_at' => $code->expiresAt,
                'must_choose_password' => true,
                'added_by' => auth()->id(),
            ]);

            self::record(Action::PERSON_ADDED, $person, null, ['name' => $name, 'sign_in_name' => $signInName, 'role' => $role->value]);

            return $person->setRelation('user', $user);
        });

        return [$person, $code];
    }

    /** A new code for someone who forgot their password: their old one stops working, and they are signed out everywhere. */
    public function newCode(HouseholdPerson $person): OneTimeCode
    {
        return $this->giveCode($person, static function (HouseholdPerson $person): void {
            if (! $person->maySignIn()) {
                throw new KeepException("{$person->user->name} is turned off. Turn them on again to make a code.");
            }

            self::record(Action::PERSON_CODE_MADE, $person, null, ['name' => $person->user->name]);
        });
    }

    /** Let someone turned off or removed sign in again, with a new code: their old password is gone. */
    public function turnOn(HouseholdPerson $person): OneTimeCode
    {
        return $this->giveCode($person, static function (HouseholdPerson $person): void {
            if ($person->maySignIn()) {
                throw new KeepException("{$person->user->name} can sign in already.");
            }

            self::record(Action::PERSON_TURNED_ON, $person, null, ['name' => $person->user->name]);
            $person->active = true;
            $person->removed_at = null;
        });
    }

    public function changeRole(HouseholdPerson $person, Role $role): void
    {
        self::assertGiven($role);

        $this->change($person, static function (HouseholdPerson $person) use ($role): void {
            if ($person->role === $role) {
                return;
            }

            self::record(Action::PERSON_ROLE_CHANGED, $person, ['role' => $person->role->value], ['name' => $person->user->name, 'role' => $role->value]);
            $person->role = $role;
        });
    }

    /** Sign the person out everywhere and stop them signing in. */
    public function turnOff(HouseholdPerson $person): void
    {
        $this->change($person, function (HouseholdPerson $person): void {
            if (! $person->active) {
                return;
            }

            $this->shutOut($person);
            self::record(Action::PERSON_TURNED_OFF, $person, null, ['name' => $person->user->name]);
        });
    }

    /** The same, and off the list of people. Their name stays in the history, and their sign-in name stays taken. */
    public function remove(HouseholdPerson $person): void
    {
        $this->change($person, function (HouseholdPerson $person): void {
            if ($person->removed_at !== null) {
                return;
            }

            $this->shutOut($person);
            $person->removed_at = self::now();
            self::record(Action::PERSON_REMOVED, $person, null, ['name' => $person->user->name]);
        });
    }

    /**
     * The first sign-in: the person's own password in place of the code, which
     * then stops working. Every other session signed in with the code ends;
     * the one given goes on, with a new identity.
     *
     * @throws KeepException the password can't be used, or there is no code waiting
     */
    public function choosePassword(User $user, #[SensitiveParameter] string $password, Session $session): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new KeepException('Use a password of '.self::MIN_PASSWORD.' characters or more.');
        }

        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            throw new KeepException('That password is too long. Use '.self::MAX_PASSWORD_BYTES.' characters or fewer.');
        }

        $hash = Hash::make($password);

        Saving::run(function () use ($user, $password, $hash): void {
            $person = HouseholdPerson::query()->with('user')->where('user_id', $user->id)->lockForUpdate()->first();

            if ($person === null || ! $person->maySignIn() || ! $person->must_choose_password) {
                throw new KeepException('This one-time code was used already. Sign in with the password that was chosen.');
            }

            if ($person->codeRanOut(self::now())) {
                throw new KeepException('This code has run out. Ask for a new one.');
            }

            if (Hash::check(OneTimeCode::read($password), $person->user->getAuthPassword())) {
                throw new KeepException('That is the one-time code. Choose a password of your own.');
            }

            $person->user->password = $hash;
            $person->user->save();
            $person->must_choose_password = false;
            $person->code_expires_at = null;
            $person->save();

            $this->endSessions($person);
            self::record(Action::PERSON_PASSWORD_CHOSEN, $person, null, ['name' => $person->user->name]);
        });

        $user->refresh();
        $session->migrate(true);
        SignInMark::put($session, $user);
    }

    /**
     * Change a person's row in a save of its own, as it is now rather than as
     * the page read it.
     *
     * @param  callable(HouseholdPerson): void  $change
     */
    private function change(HouseholdPerson $person, callable $change): void
    {
        Saving::run(static function () use ($person, $change): void {
            $fresh = HouseholdPerson::query()->with('user')->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $change($fresh);
            $fresh->save();
        });

        $person->refresh();
    }

    /** @param  callable(HouseholdPerson): void  $first  refuses, or changes what goes with the code */
    private function giveCode(HouseholdPerson $person, callable $first): OneTimeCode
    {
        $code = $this->freshCode();
        $hash = Hash::make($code->plain());

        $this->change($person, function (HouseholdPerson $person) use ($first, $code, $hash): void {
            $first($person);
            $person->user->password = $hash;
            $person->user->save();
            $person->must_choose_password = true;
            $person->code_expires_at = $code->expiresAt;
            $this->endSessions($person);
        });

        return $code;
    }

    /** No password opens the account any more, no code waits, and no session is left. */
    private function shutOut(HouseholdPerson $person): void
    {
        $person->user->password = Hash::make(Str::random(64));
        $person->user->save();
        $person->active = false;
        $person->must_choose_password = false;
        $person->code_expires_at = null;
        $this->endSessions($person);
    }

    /** Where the database keeps the sessions, the person's go. SignInMark ends them wherever else they are kept. */
    private function endSessions(HouseholdPerson $person): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table((string) config('session.table'))->where('user_id', $person->user_id)->delete();
        }
    }

    private function freshCode(): OneTimeCode
    {
        return OneTimeCode::make(self::now()->addHours(self::CODE_HOURS));
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(Clock::utc())->startOfSecond();
    }

    private static function assertGiven(Role $role): void
    {
        if ($role === Role::Owner) {
            throw new InvalidArgumentException('The owner is the account made at setup; no one else is given that role.');
        }
    }

    private static function name(string $name): string
    {
        $name = Str::squish($name);

        if ($name === '') {
            throw new KeepException('Enter a name.');
        }

        if (mb_strlen($name) > self::MAX_NAME) {
            throw new KeepException('Use a name of '.self::MAX_NAME.' characters or fewer.');
        }

        return $name;
    }

    /** As the sign-in page reads it: no space at either end, small letters. */
    private static function signInName(string $name): string
    {
        $name = Str::lower(Str::squish($name));

        if ($name === '') {
            throw new KeepException('Enter a sign-in name.');
        }

        if (mb_strlen($name) > self::MAX_SIGN_IN_NAME) {
            throw new KeepException('Use a sign-in name of '.self::MAX_SIGN_IN_NAME.' characters or fewer.');
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private static function record(string $action, HouseholdPerson $person, ?array $before, ?array $after): void
    {
        History::record($action, 'person', $person->user_id, $before, $after);
    }
}
