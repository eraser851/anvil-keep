<?php

namespace App\People;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use SensitiveParameter;

/**
 * Laravel's own check of a password at sign-in, with the household's people in
 * mind (Keep 0.7): someone turned off or removed is refused as a wrong
 * password is, and a one-time code may be typed with or without its spaces, in
 * small letters or large. The shared platform's sign-in page is unchanged.
 */
final class HouseholdUserProvider extends EloquentUserProvider
{
    public function __construct(Hasher $hasher, private readonly People $people)
    {
        parent::__construct($hasher, User::class);
    }

    public function validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool
    {
        // The hash is always checked, so an answer takes as long for someone turned off as for a wrong password.
        $right = parent::validateCredentials($user, $this->asKept($user, $credentials));

        return $right && $this->people->role($user) !== null;
    }

    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        parent::rehashPasswordIfRequired($user, $this->asKept($user, $credentials), $force);
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    private function asKept(Authenticatable $user, #[SensitiveParameter] array $credentials): array
    {
        if (is_string($credentials['password'] ?? null) && $this->people->person($user)?->must_choose_password === true) {
            $credentials['password'] = OneTimeCode::read($credentials['password']);
        }

        return $credentials;
    }
}
