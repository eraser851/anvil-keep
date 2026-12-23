<?php

namespace Tests\Feature\Vault;

use Anvil\Platform\SettingsStore;
use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\HouseholdPerson;
use App\Models\User;
use App\Models\VaultKey;
use App\People\Role;
use App\Vault\PassphraseRefused;
use App\Vault\Vault;
use App\Vault\VaultCrypto;
use App\Vault\VaultKeys;
use App\Vault\VaultUnlock;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Support\HouseholdRoles;
use Tests\Support\UsesThePassphrase;
use Tests\TestCase;

/**
 * KEEP_0.7_PLAN.md section E, proof 2: the split unlock. Real sessions in the
 * database and browsers with their own cookies; each request starts with
 * nothing in memory from the last.
 */
class Proof2SplitUnlockTest extends TestCase
{
    use RunsOnEngines;
    use StartsSignedOut;
    use UsesThePassphrase;

    /** @var array{dana: User, luis: User, sam: User, elena: User} */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->users = HouseholdRoles::make();
        app(Vault::class)->put('a synthetic document');
        $this->turnItOn($this->users['dana']);
        $this->giveTheServicesAddresses();
    }

    private function unlocked(string $browser, string $who = 'dana'): void
    {
        $this->signInOn($browser, $this->users[$who]);
        $this->unlockOn($browser)->assertOk();
        $this->assertUnlockedOn($browser, true);
    }

    /** @return list<string> why each unlock ended, in order */
    private function endings(): array
    {
        return HistoryEntry::query()->where('action', Action::VAULT_LOCKED)->orderBy('id')->get()->map(static fn (HistoryEntry $e): string => $e->new_values['why'])->all();
    }

    private function sentCookie(bool $https): Cookie
    {
        $this->signInOn('one', $this->users['dana'], $https);
        $response = $this->unlockOn('one', https: $https)->assertOk();
        $cookies = array_values(array_filter($response->headers->getCookies(), static fn (Cookie $c): bool => $c->getName() === VaultUnlock::COOKIE));
        $this->assertCount(1, $cookies);

        return $cookies[0];
    }

    public function test_proof_2_the_cookie_over_plain_http_on_this_computer(): void
    {
        $cookie = $this->sentCookie(false);
        $this->assertSame([true, 'strict', false, '/', null, 0], [$cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->isSecure(), $cookie->getPath(), $cookie->getDomain(), $cookie->getExpiresTime()]);
    }

    public function test_proof_2_the_cookie_over_https(): void
    {
        $cookie = $this->sentCookie(true);
        $this->assertSame([true, 'strict', true, '/', null, 0], [$cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->isSecure(), $cookie->getPath(), $cookie->getDomain(), $cookie->getExpiresTime()]);
    }

    public function test_proof_2_neither_half_opens_alone_and_the_server_keeps_only_one(): void
    {
        $this->signInOn('one', $this->users['dana']);
        $response = $this->unlockOn('one');
        $browserKey = (string) base64_decode((string) $response->getCookie(VaultUnlock::COOKIE)?->getValue(), true);
        $this->assertSame(32, strlen($browserKey));
        $vaultKey = (string) app(VaultKeys::class)->open(VaultKey::query()->sole());

        // The server: the sealed half, and neither key anywhere in the database.
        $payloads = DB::table('sessions')->pluck('payload')->map(static fn ($p): string => (string) base64_decode((string) $p, true))->implode("\n");
        $everything = $payloads.json_encode(array_map(static fn (string $t) => DB::table($t)->get(), ['vault_keys', 'stored_files', 'cache']), JSON_INVALID_UTF8_SUBSTITUTE);
        foreach ([$browserKey, $vaultKey] as $key) {
            foreach ([$key, base64_encode($key), bin2hex($key), rtrim(base64_encode($key), '=')] as $form) {
                $this->assertFalse(str_contains($everything, $form), 'a key is kept by the server');
            }
        }
        $kept = session()->get('vault_unlock');
        $sealed = $kept['keys'][VaultKey::query()->sole()->id];
        $context = 'anvil-keep/unlock/v1|'.$kept['id'].'|'.$this->users['dana']->id.'|'.VaultKey::query()->sole()->id.'|'.$kept['mark'];

        // Together they open it; the sealed half opens with no other key, and under no other unlock id, person or passphrase.
        $this->assertTrue(VaultCrypto::openHalf($sealed, $browserKey, $context) === $vaultKey);
        $this->assertNull(VaultCrypto::openHalf($sealed, VaultCrypto::newKey(), $context));
        $this->assertNull(VaultCrypto::openHalf($sealed, $browserKey, str_replace($kept['id'], bin2hex(random_bytes(16)), $context)));
        $this->assertNull(VaultCrypto::openHalf($sealed, $browserKey, str_replace($kept['mark'], hash('sha256', 'x'), $context)));
        $this->assertNull(VaultCrypto::openHalf($sealed, $browserKey, str_replace('|'.$this->users['dana']->id.'|', '|99|', $context)));

        // The session without the cookie: locked, and not ended.
        $cookie = $this->browsers['one'][VaultUnlock::COOKIE];
        unset($this->browsers['one'][VaultUnlock::COOKIE]);
        $this->assertUnlockedOn('one', false);
        $this->browsers['one'][VaultUnlock::COOKIE] = $cookie;
        $this->assertUnlockedOn('one', true);

        // The cookie with another session, even the same person's: locked.
        $this->signInOn('two', $this->users['dana']);
        $this->browsers['two'][VaultUnlock::COOKIE] = $cookie;
        $this->assertUnlockedOn('two', false);
    }

    public function test_proof_2_a_sealed_half_put_in_another_unlock_does_not_open(): void
    {
        $this->unlocked('one');
        $first = session()->get('vault_unlock');
        $cookie = $this->browsers['one'][VaultUnlock::COOKIE];
        $this->travel(1)->minutes();
        $this->unlockOn('one')->assertOk();
        $second = session()->get('vault_unlock');
        $this->assertNotSame($first['id'], $second['id']);

        // The first unlock's cookie and sealed half, under the second's id.
        session()->put('vault_unlock', ['keys' => $first['keys']] + $second);
        session()->save();
        $this->browsers['one'][VaultUnlock::COOKIE] = $cookie;
        $this->assertUnlockedOn('one', false);
    }

    public function test_proof_2_it_survives_a_new_session_id(): void
    {
        $this->unlocked('one');
        $before = session()->getId();
        session()->migrate(true);
        session()->save();
        $this->assertNotSame($before, session()->getId());
        $name = (string) config('session.cookie');
        $this->browsers['one'][$name] = encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()).session()->getId(), false);
        $this->assertUnlockedOn('one', true);

        // Signing in again as the same person, which is a new id too.
        $this->signInOn('one', $this->users['dana']);
        $this->assertUnlockedOn('one', true);
    }

    public function test_proof_2_it_ends_after_15_minutes_without_use_and_not_before(): void
    {
        $this->unlocked('one');

        foreach ([899, 899] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->assertUnlockedOn('one', true);
        }

        $this->travel(900)->seconds();
        $this->assertUnlockedOn('one', false);
        $this->assertArrayNotHasKey(VaultUnlock::COOKIE, $this->browsers['one'], 'the cookie is taken back');
        $this->assertSame(['idle'], $this->endings());
    }

    public function test_proof_2_it_ends_when_the_app_lock_locks_by_itself(): void
    {
        app(SettingsStore::class)->updateLockMinutes(5);
        $this->unlocked('one');
        $this->travel(301)->seconds();
        $this->browse('one', 'GET', '/taxes')->assertRedirect(route('lock.show'));
        $this->assertSame(['app_lock'], $this->endings());
        $this->assertFalse(session()->has('vault_unlock'));

        $this->browse('one', 'POST', '/lock', ['password' => HouseholdRoles::PASSWORD]);
        $this->assertUnlockedOn('one', false);
    }

    public function test_proof_2_it_ends_with_lock_now_of_the_app(): void
    {
        app(SettingsStore::class)->updateLockMinutes(5);
        $this->unlocked('one');
        $this->browse('one', 'POST', route('lock.now', absolute: false));
        $this->assertSame(['app_lock'], $this->endings());
        $this->assertFalse(session()->has('vault_unlock'));
        $this->assertArrayNotHasKey(VaultUnlock::COOKIE, $this->browsers['one']);
    }

    public function test_proof_2_it_ends_at_sign_out(): void
    {
        $this->unlocked('one');
        $cookie = $this->browsers['one'][VaultUnlock::COOKIE];
        $this->browse('one', 'POST', '/logout')->assertRedirect();
        $this->assertSame(['signed_out'], $this->endings());
        $this->signInOn('one', $this->users['dana']);
        $this->browsers['one'][VaultUnlock::COOKIE] = $cookie;
        $this->assertUnlockedOn('one', false);
    }

    public function test_proof_2_it_ends_on_lock_now_in_that_session_only(): void
    {
        $this->unlocked('one');
        $this->unlocked('two', 'luis');
        $this->browse('one', 'POST', '/test-vault/lock')->assertOk();
        $this->assertUnlockedOn('one', false);
        $this->assertUnlockedOn('two', true);
        $this->assertSame(['by_hand'], $this->endings());
    }

    public function test_proof_2_every_session_ends_when_the_passphrase_is_changed(): void
    {
        $this->unlocked('one');
        $this->unlocked('two', 'luis');
        $this->browse('one', 'POST', '/test-vault/change', ['passphrase' => self::PHRASE, 'new' => 'nine green doors by the sea'])->assertOk();
        $this->assertUnlockedOn('one', false);
        $this->assertUnlockedOn('two', false);
        $this->assertSame(['passphrase_changed', 'passphrase_changed'], $this->endings());
        $this->unlockOn('two', 'nine green doors by the sea')->assertOk();
        $this->assertUnlockedOn('two', true);
    }

    public function test_proof_2_every_session_ends_when_it_is_turned_off(): void
    {
        $this->unlocked('one');
        $this->unlocked('two', 'luis');
        $this->browse('one', 'POST', '/test-vault/off')->assertOk();
        $this->assertUnlockedOn('one', false);
        $this->assertUnlockedOn('two', false);
        $this->assertSame(['passphrase_changed', 'passphrase_changed'], $this->endings());
    }

    public function test_proof_2_it_ends_when_the_person_becomes_a_viewer_or_is_turned_off(): void
    {
        $this->unlocked('one', 'luis');
        $luis = HouseholdPerson::query()->where('user_id', $this->users['luis']->id)->sole();
        $luis->forceFill(['role' => Role::Viewer])->save();
        $this->assertUnlockedOn('one', false);
        $this->assertSame(['role'], $this->endings());

        $luis->forceFill(['role' => Role::Member])->save();
        $this->unlockOn('one')->assertOk();
        $luis->forceFill(['active' => false])->save();
        $this->browse('one', 'GET', '/test-vault/state')->assertRedirect();
        $this->assertSame(['role', 'signed_out'], $this->endings());
    }

    public function test_the_two_steps_of_turning_it_on(): void
    {
        $this->unlocked('one');
        $this->browse('one', 'POST', '/test-vault/off')->assertOk();
        $this->withoutExceptionHandling();

        $key = (string) $this->browse('one', 'POST', '/test-vault/choose', ['passphrase' => self::PHRASE, 'again' => self::PHRASE, 'understood' => 'I understand'])->assertOk()->json('key');
        $this->assertSame(VaultCrypto::WRAPPING, VaultKey::query()->sole()->wrapping, 'nothing is on yet');
        $payload = (string) base64_decode((string) DB::table('sessions')->where('id', session()->getId())->value('payload'), true);
        $this->assertFalse(str_contains($payload, explode('-', $key)[0].'-') || str_contains($payload, self::PHRASE));
        $this->browse('one', 'GET', '/test-vault/key')->assertExactJson(['key' => $key]);
        $this->signInOn('two', $this->users['dana']);
        $this->browse('two', 'GET', '/test-vault/key')->assertExactJson(['key' => null]);

        // A group wrong: said by its own box, and the key is still there.
        $groups = explode('-', $key);
        try {
            $this->browse('one', 'POST', '/test-vault/confirm', ['g3' => 'OOOO', 'g7' => $groups[6]]);
            $this->fail();
        } catch (PassphraseRefused $e) {
            $this->assertSame(['group_3' => "That isn't group 3. Look again at the key above."], $e->errors);
        }

        $this->browse('one', 'POST', '/test-vault/confirm', ['g3' => strtolower($groups[2]), 'g7' => $groups[6]])->assertOk();
        $this->assertSame(VaultCrypto::PASSPHRASE_WRAPPING, VaultKey::query()->sole()->wrapping);
        $this->assertUnlockedOn('one', true);
        $this->browse('one', 'GET', '/test-vault/key')->assertExactJson(['key' => null]);

        // The recovery key that was shown is the one that works: a new passphrase by it, and unlocked.
        $this->browse('two', 'POST', '/test-vault/recover', ['key' => $key, 'passphrase' => 'nine green doors by the sea'])->assertOk();
        $this->assertUnlockedOn('two', true);
        $this->assertUnlockedOn('one', false);
    }

    public function test_a_setup_left_for_15_minutes_is_over(): void
    {
        $this->unlocked('one');
        $this->browse('one', 'POST', '/test-vault/off')->assertOk();
        $this->browse('one', 'POST', '/test-vault/choose', ['passphrase' => self::PHRASE, 'again' => self::PHRASE, 'understood' => 'I understand'])->assertOk();
        $this->travel(900)->seconds();
        $this->browse('one', 'GET', '/test-vault/key')->assertExactJson(['key' => null]);
        $this->assertFalse(session()->has('vault_setup'));
    }
}
