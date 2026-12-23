<?php

namespace Tests\Support;

use Anvil\Core\Clock;
use App\Models\User;
use App\Vault\DerivationTurn;
use App\Vault\Passphrase;
use App\Vault\PassphraseSetup;
use App\Vault\RecoveryKey;
use App\Vault\VaultKeys;
use App\Vault\VaultUnlock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * The documents passphrase in tests, before Keep has pages for it: turning it
 * on by the service, and browsers with cookies of their own and sessions in
 * the database, on addresses that exist only in the test and call the
 * services as a page will.
 */
trait UsesThePassphrase
{
    private const PHRASE = 'seven quiet lamps in the hall';

    /** @var array<string, array<string, string>> browser => cookie => value, as the browser holds them */
    private array $browsers = [];

    protected function turnItOn(User $owner, string $phrase = self::PHRASE): RecoveryKey
    {
        $recovery = RecoveryKey::make();
        app(Passphrase::class)->turnOn($owner, app(DerivationTurn::class)->forNew($phrase), $recovery);

        return $recovery;
    }

    /** As the start of anyone's next request: no key is in memory. */
    protected function lockEveryone(): void
    {
        app(VaultKeys::class)->forget();
    }

    protected function unlockHere(User $user, string $phrase = self::PHRASE): int
    {
        return app(VaultUnlock::class)->unlock($this->aRequest(), $user, $phrase);
    }

    protected function aRequest(string $address = '127.0.0.1'): Request
    {
        $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => $address]);
        $request->setLaravelSession(session()->driver());

        return $request;
    }

    /** Addresses for these tests only. */
    protected function giveTheServicesAddresses(): void
    {
        config(['session.driver' => 'database']);

        Route::middleware(['web', 'auth'])->prefix('test-vault')->group(function (): void {
            Route::post('unlock', fn (Request $r, VaultUnlock $u) => ['settled' => $u->unlock($r, $r->user(), (string) $r->input('passphrase'))]);
            Route::post('recover', fn (Request $r, VaultUnlock $u) => ['settled' => $u->recover($r, $r->user(), (string) $r->input('key'), (string) $r->input('passphrase'), (string) $r->input('passphrase'))]);
            Route::post('lock', function (Request $r, VaultUnlock $u): array {
                $u->lock($r, $r->user());

                return [];
            });
            Route::get('state', fn (VaultUnlock $u) => ['unlocked' => $u->isUnlocked()]);
            Route::post('change', function (Request $r, Passphrase $p): array {
                $p->change($r->user(), $r->ip(), (string) $r->input('passphrase'), (string) $r->input('new'), (string) $r->input('new'));

                return [];
            });
            Route::post('off', function (Request $r, Passphrase $p): array {
                $p->turnOff($r->user());

                return [];
            });
            Route::post('choose', fn (Request $r, PassphraseSetup $s) => ['key' => $s->choose($r, $r->user(), (string) $r->input('passphrase'), (string) $r->input('again'), (string) $r->input('understood'))->text()]);
            Route::get('key', fn (Request $r, PassphraseSetup $s) => ['key' => $s->recoveryKey($r, $r->user())?->text()]);
            Route::post('confirm', function (Request $r, PassphraseSetup $s): array {
                $s->confirm($r, $r->user(), [3 => (string) $r->input('g3'), 7 => (string) $r->input('g7')]);

                return [];
            });
        });
    }

    /** One request from a browser with its own cookies, in an application that remembers nothing of the last one. */
    protected function browse(string $browser, string $method, string $uri, array $data = [], bool $https = false): TestResponse
    {
        Auth::forgetGuards();
        app('session')->forgetDrivers();
        app('cookie')->flushQueuedCookies();
        foreach (['session.store', 'redirect', 'Illuminate\Contracts\Routing\ResponseFactory'] as $held) {
            app()->forgetInstance($held);
        }

        $response = $this->call($method, ($https ? 'https' : 'http').'://localhost'.$uri, $data, $this->browsers[$browser] ?? []);

        foreach ($response->headers->getCookies() as $cookie) {
            // By the test's clock, not the computer's.
            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() <= Clock::utc()->getTimestamp()) {
                unset($this->browsers[$browser][$cookie->getName()]);
            } else {
                $this->browsers[$browser][$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $response;
    }

    protected function signInOn(string $browser, User $user, bool $https = false): void
    {
        $this->browse($browser, 'POST', '/login', ['email' => $user->email, 'password' => HouseholdRoles::PASSWORD], $https)->assertRedirect();
    }

    protected function unlockOn(string $browser, string $phrase = self::PHRASE, bool $https = false): TestResponse
    {
        return $this->browse($browser, 'POST', '/test-vault/unlock', ['passphrase' => $phrase], $https);
    }

    protected function assertUnlockedOn(string $browser, bool $unlocked): void
    {
        $this->browse($browser, 'GET', '/test-vault/state')->assertOk()->assertExactJson(['unlocked' => $unlocked]);
    }
}
