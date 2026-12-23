<?php

namespace App\Vault;

use App\Support\KeepException;

/**
 * An unlock (or any other use of the passphrase) that was refused, with what a
 * page needs to say so (Keep 0.7, H12; mockup documents-unlock-wrong): why, and
 * the seconds until another try is taken.
 */
final class UnlockRefused extends KeepException
{
    public const WRONG = 'wrong';

    public const WAIT = 'wait';

    public const BUSY = 'busy';

    private function __construct(string $message, public readonly string $why, public readonly int $waitSeconds)
    {
        parent::__construct($message);
    }

    public static function wrong(bool $recoveryKey, int $waitSeconds): self
    {
        return new self(($recoveryKey ? 'That recovery key' : 'That passphrase').' doesn\'t open the vault. Wait '.self::time($waitSeconds).' before the next try.', self::WRONG, $waitSeconds);
    }

    public static function wait(int $waitSeconds): self
    {
        return new self('The next try is possible in '.self::time($waitSeconds).'.', self::WAIT, $waitSeconds);
    }

    public static function busy(): self
    {
        return new self('Keep is checking another passphrase right now, and does one at a time. Try again in a few seconds.', self::BUSY, 0);
    }

    /** "4 seconds", "1 second", "15 minutes" (rounded up). */
    public static function time(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.($seconds === 1 ? ' second' : ' seconds');
        }

        $minutes = (int) ceil($seconds / 60);

        return $minutes.($minutes === 1 ? ' minute' : ' minutes');
    }
}
