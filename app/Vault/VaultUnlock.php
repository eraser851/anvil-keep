<?php

namespace App\Vault;

use Anvil\Core\Clock;
use Anvil\Platform\Lock\AppLock;
use App\History\Action;
use App\History\History;
use App\Models\User;
use App\People\People;
use App\People\RefusedByRole;
use App\Support\KeepException;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use SensitiveParameter;

/**
 * A session that has unlocked the vault (Keep 0.7, plan section C, H12).
 *
 * At an unlock Keep makes a random session key, seals the vault key under it,
 * keeps the sealed half in the session, which the database holds, and sends
 * the session key to the browser and nowhere else (SplitCookie). Neither half
 * opens anything alone. The sealed half's associated data names a random
 * unlock id kept beside it, the person and the passphrase's seal: not the
 * session's id, which changes at sign-in and when the app lock is unlocked,
 * and the unlock is meant to outlive the change of id.
 *
 * It ends after 15 minutes without use (any page, as the app lock counts it),
 * when the app lock locks, at sign-out, on lock(), when the person may no
 * longer open files, and in every session when the passphrase is changed or
 * turned off. Ending it forgets the sealed half, and with it the cookie is
 * worth nothing. App\Http\Middleware\LocksTheVault asks on every request.
 *
 * A request without the cookie (one that came from another site's link, or
 * from a browser closed since) finds the vault locked, and ends nothing.
 */
final class VaultUnlock
{
    public const COOKIE = 'anvil-keep-vault';

    /** Seconds without use: 15 minutes. */
    public const IDLE = 900;

    /** Why an unlock ended, as the history keeps it. */
    public const BY_HAND = 'by_hand';

    public const IDLED = 'idle';

    public const APP_LOCKED = 'app_lock';

    public const SIGNED_OUT = 'signed_out';

    public const PASSPHRASE_CHANGED = 'passphrase_changed';

    public const MAY_NOT = 'role';

    /** The session's key for the sealed half. */
    private const KEPT = 'vault_unlock';

    /** The app lock's own addresses and signing out are not use, as the app lock has it. */
    private const NOT_USE = ['lock.*', 'logout'];

    public function __construct(
        private readonly VaultKeys $keys,
        private readonly Vault $vault,
        private readonly PassphraseCheck $check,
        private readonly Passphrase $passphrase,
        private readonly OldWraps $oldWraps,
        private readonly AppLock $appLock,
        private readonly People $people,
    ) {}

    /**
     * Unlock the vault for this session with the passphrase. Files added while
     * it was locked are settled now.
     *
     * @return int how many were
     *
     * @throws UnlockRefused|PassphraseRefused|RefusedByRole|KeepException as PassphraseCheck::byPassphrase()
     */
    public function unlock(Request $request, User $user, #[SensitiveParameter] string $passphrase): int
    {
        // Read before the check: if the passphrase is changed at this very moment, this unlock is over at the next request.
        $mark = $this->keys->passphraseMark();

        return $this->begin($request, $user, $this->check->byPassphrase($user, $request->ip(), $passphrase), 'passphrase', $mark);
    }

    /** The same with the recovery key. */
    public function unlockWithRecoveryKey(Request $request, User $user, #[SensitiveParameter] string $recoveryKey): int
    {
        $mark = $this->keys->passphraseMark();

        return $this->begin($request, $user, $this->check->byRecoveryKey($user, $request->ip(), $recoveryKey), 'recovery_key', $mark);
    }

    /** Forgotten the passphrase: a new one, by the recovery key, and unlocked with it (mockup documents-recover). */
    public function recover(Request $request, User $user, #[SensitiveParameter] string $recoveryKey, #[SensitiveParameter] string $new, #[SensitiveParameter] string $again): int
    {
        return $this->begin($request, $user, $this->passphrase->change($user, $request->ip(), $recoveryKey, $new, $again, withRecoveryKey: true), 'recovery_key');
    }

    /**
     * Unlock this session with keys just opened, or just sealed by turning the passphrase on.
     *
     * @param  array<int, string>  $keys
     * @param  string  $with  "passphrase", "recovery_key" or "turning_on", for the history
     * @param  string|null  $mark  the passphrase's seal it was made with, when that was read before
     * @return int how many files added while it was locked were settled
     */
    public function begin(Request $request, User $user, #[SensitiveParameter] array $keys, string $with, ?string $mark = null): int
    {
        $mark ??= (string) $this->keys->passphraseMark();
        $id = bin2hex(random_bytes(16));
        $browserKey = VaultCrypto::newKey();
        $sealed = [];

        foreach ($keys as $keyId => $key) {
            $sealed[$keyId] = VaultCrypto::sealHalf($key, $browserKey, self::context($id, $user, $keyId, $mark));
        }

        $request->session()->put(self::KEPT, ['id' => $id, 'user' => $user->id, 'mark' => $mark, 'keys' => $sealed, 'used_at' => self::now()]);
        SplitCookie::send($request, self::COOKIE, $browserKey);
        sodium_memzero($browserKey);
        $this->keys->unlockWith($keys);
        $settled = $this->vault->settle();

        if ($this->oldWraps->state() === OldWraps::LEFT) {
            $this->oldWraps->erase();
        }

        History::record(Action::VAULT_UNLOCKED, 'vault', null, null, ['with' => $with, 'settled' => $settled['settled'], 'not_settled' => $settled['failed']], ['user_id' => $user->id]);

        return $settled['settled'];
    }

    /** Whether the vault is unlocked for this request. With the passphrase off there is nothing to unlock, and this is false. */
    public function isUnlocked(): bool
    {
        return $this->keys->areUnlocked();
    }

    /** "Lock the vault now". */
    public function lock(Request $request, User $user, string $why = self::BY_HAND): void
    {
        $this->end($request->session(), $user, $why);
        SplitCookie::forget($request, self::COOKIE);
    }

    /**
     * At the start of a request: end the unlock if anything ends it, or give
     * this request the vault keys and count it as use.
     */
    public function resume(Request $request, User $user): void
    {
        $session = $request->session();
        $kept = $session->get(self::KEPT);

        // The page script's question whether the app is locked changes nothing, here as there.
        if ($kept === null || $request->routeIs('lock.status')) {
            return;
        }

        if (! self::isWhole($kept) || $kept['user'] !== $user->id) {
            $session->forget(self::KEPT);

            return;
        }

        $now = self::now();
        $over = match (true) {
            $this->people->role($user)?->mayOpenFiles() !== true => self::MAY_NOT,
            $this->appLock->isLocked($session, $user) => self::APP_LOCKED,
            $now - $kept['used_at'] >= self::IDLE || $now < $kept['used_at'] => self::IDLED,
            $kept['mark'] !== $this->keys->passphraseMark() => self::PASSPHRASE_CHANGED,
            default => null,
        };

        if ($over !== null) {
            $this->lock($request, $user, $over);

            return;
        }

        $browserKey = SplitCookie::read($request, self::COOKIE);

        if ($browserKey === null) {
            return;
        }

        $keys = [];

        foreach ($kept['keys'] as $keyId => $sealed) {
            $key = is_string($sealed) ? VaultCrypto::openHalf($sealed, $browserKey, self::context($kept['id'], $user, (int) $keyId, $kept['mark'])) : null;

            if ($key === null) {
                // Not this unlock's cookie: nothing opens, and nothing is said about which half was wrong.
                return;
            }

            $keys[(int) $keyId] = $key;
        }

        sodium_memzero($browserKey);
        $this->keys->unlockWith($keys);

        if (! $request->routeIs(...self::NOT_USE)) {
            $session->put(self::KEPT, ['used_at' => $now] + $kept);
        }
    }

    /** At the end of a request: the app may have been locked in it, and a cookie with no other half is taken back. */
    public function finish(Request $request): void
    {
        $session = $request->session();
        $user = $request->user();

        if ($user instanceof User && $session->has(self::KEPT) && $this->appLock->lockedBy($session, $user) !== null) {
            $this->lock($request, $user, self::APP_LOCKED);
        } elseif (! $session->has(self::KEPT) && $request->cookies->has(self::COOKIE)) {
            SplitCookie::forget($request, self::COOKIE);
        }
    }

    /** Signing out, from Laravel's events: the session is emptied after this. */
    public function signedOut(Logout|CurrentDeviceLogout $event): void
    {
        if ($event->user instanceof User) {
            $this->end(session()->driver(), $event->user, self::SIGNED_OUT);
        }
    }

    private function end(Session $session, User $user, string $why): void
    {
        $this->keys->lockAgain();

        if ($session->pull(self::KEPT) !== null) {
            History::record(Action::VAULT_LOCKED, 'vault', null, null, ['why' => $why], ['user_id' => $user->id]);
        }
    }

    private static function isWhole(mixed $kept): bool
    {
        return is_array($kept) && is_string($kept['id'] ?? null) && is_int($kept['user'] ?? null) && is_string($kept['mark'] ?? null)
            && is_array($kept['keys'] ?? null) && $kept['keys'] !== [] && is_int($kept['used_at'] ?? null);
    }

    private static function context(string $unlockId, User $user, int $keyId, string $mark): string
    {
        return 'anvil-keep/unlock/v1|'.$unlockId.'|'.$user->id.'|'.$keyId.'|'.$mark;
    }

    private static function now(): int
    {
        return Clock::utc()->getTimestamp();
    }
}
