<?php

namespace App\People;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sign-ins, sign-outs and failed sign-ins in the history (Keep 0.7, H8), from
 * Laravel's own events, which the shared platform's sign-in and app lock fire.
 *
 * A failed sign-in keeps the sign-in name that was typed and never the
 * password, not even its length. If someone typed the same text in both
 * boxes, the name is left out too.
 *
 * Nothing is kept while nobody has an account: a backup or an export can only
 * be brought into an empty database, and setup offers both.
 *
 * An entry that can't be written is reported and stops nobody signing in or out.
 */
final class RecordsSignIns
{
    public function __construct(private readonly People $people) {}

    /** @return array<class-string, string> */
    public function subscribe(Dispatcher $events): array
    {
        return [Login::class => 'signedIn', Logout::class => 'signedOut', Failed::class => 'failed'];
    }

    public function signedIn(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $user = $event->user;
        SignInMark::put(session()->driver(), $user);

        self::quietly(function () use ($user): void {
            $person = $this->people->person($user);

            // A code past its time: the next request signs them out again (AdmitsHouseholdPeople).
            if ($person?->codeRanOut(CarbonImmutable::instance(Clock::utc())) === true) {
                History::record(Action::PERSON_CODE_RAN_OUT, 'person', $user->id, null, ['name' => $user->name], ['user_id' => $user->id]);

                return;
            }

            History::record(Action::PERSON_SIGNED_IN, 'person', $user->id, null, ['name' => $user->name] + ($person?->must_choose_password === true ? ['with_code' => true] : []), ['user_id' => $user->id]);
        });
    }

    public function signedOut(Logout $event): void
    {
        if ($event->user instanceof User) {
            $user = $event->user;
            self::quietly(static fn () => History::record(Action::PERSON_SIGNED_OUT, 'person', $user->id, null, ['name' => $user->name], ['user_id' => $user->id]));
        }
    }

    public function failed(Failed $event): void
    {
        $typed = $event->credentials['email'] ?? null;
        $password = $event->credentials['password'] ?? null;
        $name = is_string($typed) && ! (is_string($password) && Str::lower($typed) === Str::lower($password)) ? Str::limit($typed, 190, '') : null;
        $subject = $event->user instanceof User ? $event->user->id : null;

        self::quietly(static fn () => History::record(Action::PERSON_SIGN_IN_FAILED, 'person', $subject, null, ['typed' => $name], ['user_id' => null]));
    }

    private static function quietly(callable $record): void
    {
        try {
            if (DB::table('users')->exists()) {
                $record();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
