<?php

namespace App\People;

use App\Models\Account;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Whose accounts a page or a report counts (Keep 0.7, plan section B, H6):
 * everyone's, the shared ones, or one person's own accounts only. A person's
 * never includes the shared ones, so Shared and each person add up to
 * Everyone, to the cent. A transaction is its account's.
 */
final class Whose
{
    public const EVERYONE = 'everyone';

    public const SHARED = 'shared';

    /**
     * @param  string  $key  as a page's address and a form carry it: "everyone", "shared" or the person's user id
     * @param  int|null  $userId  the one person's
     */
    private function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly ?int $userId = null,
    ) {}

    public static function everyone(): self
    {
        return new self(self::EVERYONE, 'Everyone');
    }

    public static function shared(): self
    {
        return new self(self::SHARED, 'Shared');
    }

    public static function person(int $userId, string $name): self
    {
        return new self((string) $userId, $name, $userId);
    }

    public function isEveryone(): bool
    {
        return $this->key === self::EVERYONE;
    }

    /** In a sentence: "the shared accounts", "Luis Moreno's own accounts". */
    public function accountsOf(): string
    {
        return match ($this->key) {
            self::EVERYONE => 'all accounts',
            self::SHARED => 'the shared accounts',
            default => $this->label.'\'s own accounts',
        };
    }

    /** Where the rest is, for a page that shows one choice. */
    public function elsewhere(): string
    {
        return match ($this->key) {
            self::EVERYONE => '',
            self::SHARED => 'Each person\'s own accounts are under their name, and everything together under “Everyone”.',
            default => 'Shared accounts are under “Shared”, and everything together under “Everyone”.',
        };
    }

    /** Whether the account is counted. */
    public function holds(Account $account): bool
    {
        return $this->isEveryone() || $account->owner_user_id === $this->userId;
    }

    /**
     * Only these accounts.
     *
     * @param  Builder<Account>  $accounts
     * @return Builder<Account>
     */
    public function accounts(Builder $accounts): Builder
    {
        // where() with a null is "is null", which is Shared.
        return $this->isEveryone() ? $accounts : $accounts->where('owner_user_id', $this->userId);
    }

    /**
     * Only the rows in these accounts.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $rows
     * @return Builder<T>
     */
    public function rows(Builder $rows, string $column = 'account_id'): Builder
    {
        return $this->isEveryone() ? $rows : $rows->whereIn($column, $this->accounts(Account::query())->select('id'));
    }
}
