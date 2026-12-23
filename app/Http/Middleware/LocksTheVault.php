<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Vault\VaultKeys;
use App\Vault\VaultUnlock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whether this session's unlock of the vault still holds, on every page with a
 * session (Keep 0.7, plan section C, H12; App\Vault\VaultUnlock).
 *
 * It runs once the person is known and let in (AdmitsHouseholdPeople) and
 * before the app lock, which answers a locked session itself and lets nothing
 * behind it run: the vault must lock at the same request the app does.
 */
final class LocksTheVault
{
    public function __construct(private readonly VaultUnlock $unlock, private readonly VaultKeys $keys) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Never what an earlier request in the same process unlocked. (Not at the end of a request: a file is still being sent then.)
        $this->keys->lockAgain();

        if (! $request->hasSession()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user instanceof User) {
            $this->unlock->resume($request, $user);
        }

        $response = $next($request);
        $this->unlock->finish($request);

        return $response;
    }
}
