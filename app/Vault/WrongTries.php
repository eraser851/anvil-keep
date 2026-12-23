<?php

namespace App\Vault;

use Anvil\Core\Clock;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Wrong passphrases and recovery keys, counted per person and per address
 * (Keep 0.7, H12): after the first a wait of 4 seconds, then 8, then 16 for
 * each one up to the tenth, and 15 minutes after ten. The longer of the two
 * waits holds. A right one clears both, and so does an hour without a try.
 *
 * Read and counted inside App\Vault\DerivationTurn, so tries sent together
 * don't slip past the wait.
 */
final class WrongTries
{
    private const WAITS = [4, 8, 16];

    private const MANY = 10;

    private const LONG_WAIT = 900;

    private const FORGET_AFTER = 3600;

    /** Seconds until this person, at this address, may try again. 0: now. */
    public function wait(User $user, ?string $address): int
    {
        $now = Clock::utc()->getTimestamp();
        $until = array_map(static fn (string $key): int => self::read($key)['until'], self::keys($user, $address));

        return max(0, max($until) - $now);
    }

    /** Count a wrong one. Returns the wait it brings. */
    public function wrong(User $user, ?string $address): int
    {
        $now = Clock::utc()->getTimestamp();
        $longest = 0;

        foreach (self::keys($user, $address) as $key) {
            $count = self::read($key)['count'] + 1;
            $wait = $count >= self::MANY ? self::LONG_WAIT : self::WAITS[min($count, count(self::WAITS)) - 1];
            Cache::put($key, ['count' => $count, 'until' => $now + $wait], $wait + self::FORGET_AFTER);
            $longest = max($longest, $wait);
        }

        return $longest;
    }

    public function forget(User $user, ?string $address): void
    {
        foreach (self::keys($user, $address) as $key) {
            Cache::forget($key);
        }
    }

    /** @return array{count: int, until: int} */
    private static function read(string $key): array
    {
        $kept = Cache::get($key);

        return ['count' => (int) ($kept['count'] ?? 0), 'until' => (int) ($kept['until'] ?? 0)];
    }

    /** @return non-empty-list<string> */
    private static function keys(User $user, ?string $address): array
    {
        return ['keep-vault-tries|person|'.$user->id, 'keep-vault-tries|address|'.hash('sha256', (string) $address)];
    }
}
