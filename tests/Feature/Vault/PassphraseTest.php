<?php

namespace Tests\Feature\Vault;

use App\History\Action;
use App\History\Describe;
use App\Models\HistoryEntry;
use App\Models\StoredFile;
use App\Models\User;
use App\Models\VaultKey;
use App\People\RefusedByRole;
use App\Support\KeepException;
use App\Vault\OldWraps;
use App\Vault\Passphrase;
use App\Vault\PassphraseCheck;
use App\Vault\PassphraseRefused;
use App\Vault\RecoveryKey;
use App\Vault\UnlockRefused;
use App\Vault\Vault;
use App\Vault\VaultCrypto;
use App\Vault\VaultKeys;
use App\Vault\VaultLocked;
use App\Vault\VaultUnlock;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\HouseholdRoles;
use Tests\Support\UsesThePassphrase;
use Tests\TestCase;

/**
 * Keep 0.7, the documents passphrase (KEEP_0.7_PLAN.md section C, H10 to H15):
 * its keys, its rules, turning it on, changing it, a new recovery key, turning
 * it off, wrong tries, and what the history says.
 */
class PassphraseTest extends TestCase
{
    use RunsOnEngines;
    use UsesThePassphrase;

    /** @var array{dana: User, luis: User, sam: User, elena: User} */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->users = HouseholdRoles::make();
    }

    /** @param  class-string<\Throwable>  $class */
    private function refused(string $class, \Closure $do): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e);

            return $e;
        }

        $this->fail('It was not refused.');
    }

    public function test_a_recovery_key_is_eight_groups_of_four_and_is_read_however_it_is_typed(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $key = RecoveryKey::make();
            $this->assertMatchesRegularExpression('/^([0-9A-HJKMNP-TV-Z]{4}-){7}[0-9A-HJKMNP-TV-Z]{4}$/', $key->text());

            foreach ([$key->text(), strtolower($key->text()), str_replace('-', '', $key->text()), ' '.str_replace('-', ' ', $key->text())."\n"] as $typed) {
                $this->assertTrue(hash_equals($key->random(), (string) RecoveryKey::read($typed)?->random()));
            }
        }

        // Known answers: all zero bits, all one bits, and one bit in the first and last places.
        $this->assertSame('0000-0000-0000-0000-0000-0000-0000-0000', RecoveryKey::fromRandom(str_repeat("\0", 20))->text());
        $this->assertSame('ZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZ', RecoveryKey::fromRandom(str_repeat("\xff", 20))->text());
        $this->assertSame('G000-0000-0000-0000-0000-0000-0000-0001', RecoveryKey::fromRandom("\x80".str_repeat("\0", 18)."\x01")->text());

        foreach (['', 'ABCD', str_repeat('0', 31), str_repeat('0', 33), str_repeat('0', 31).'O', str_repeat('U', 32)] as $not) {
            $this->assertNull(RecoveryKey::read($not));
        }

        $key = RecoveryKey::fromRandom("\x80".str_repeat("\0", 18)."\x01");
        $this->assertTrue($key->groupIs(1, 'g000 '));
        $this->assertFalse($key->groupIs(3, '0001'));
        $this->assertStringNotContainsString('G000', print_r($key, true));
        // The key it makes is BLAKE2b keyed with its 20 bytes, over the plan's context.
        $this->assertSame(bin2hex(sodium_crypto_generichash('anvil-keep/recovery-key/v1', "\x80".str_repeat("\0", 18)."\x01", 32)), bin2hex($key->key()));
    }

    public function test_the_two_wraps_open_only_with_their_own_key_and_context(): void
    {
        $vault = VaultCrypto::newKey();
        $key = VaultCrypto::newKey();
        $a = VaultCrypto::sealVaultKeyByPassphrase($vault, $key);
        $b = VaultCrypto::sealVaultKeyByRecovery($vault, $key);

        $this->assertTrue(VaultCrypto::openVaultKeyByPassphrase($a, $key) === $vault);
        $this->assertTrue(VaultCrypto::openVaultKeyByRecovery($b, $key) === $vault);
        $this->assertNull(VaultCrypto::openVaultKeyByRecovery($a, $key));
        $this->assertNull(VaultCrypto::openVaultKeyByPassphrase($b, $key));
        $this->assertNull(VaultCrypto::openVaultKey($a, $key));
        $this->assertNull(VaultCrypto::openVaultKeyByPassphrase($a, VaultCrypto::newKey()));
    }

    public function test_turning_it_on_wraps_the_key_twice_removes_the_install_keys_wrap_and_touches_no_file(): void
    {
        $file = app(Vault::class)->put('a synthetic document');
        $raw = app(VaultKeys::class)->open($file->vault_key_id);
        $before = [VaultKey::query()->sole()->wrapped_key, $file->refresh()->getAttributes(), Vault::store()->hashes()];

        $recovery = $this->turnItOn($this->users['dana']);

        $row = VaultKey::query()->sole();
        $this->assertSame('passphrase-v1', $row->wrapping);
        $this->assertNotSame($before[0], $row->wrapped_key);
        $this->assertNull(VaultCrypto::openVaultKey($row->wrapped_key, app(VaultKeys::class)->installKey()), 'app.key opens nothing now');
        $this->assertSame(['algorithm' => 'argon2id13', 'opslimit' => 3, 'memlimit' => 268435456], json_decode((string) $row->kdf, true));
        $this->assertSame(16, strlen((string) base64_decode((string) $row->salt, true)));
        $this->assertTrue($raw === VaultCrypto::openVaultKeyByPassphrase($row->wrapped_key, VaultCrypto::passphraseKey(self::PHRASE, (string) base64_decode((string) $row->salt, true), 3, 268435456)));
        $this->assertTrue($raw === VaultCrypto::openVaultKeyByRecovery((string) $row->recovery_wrapped_key, $recovery->key()));
        $this->assertSame('2026-12-23 10:00:00', $row->passphrase_on_at?->format('Y-m-d H:i:s'));
        $this->assertSame([$before[1], $before[2]], [$file->refresh()->getAttributes(), Vault::store()->hashes()], 'no file and no file\'s row was touched');

        $status = app(Passphrase::class)->status();
        $this->assertTrue($status->on);
        $this->assertSame($this->engine() === 'sqlite' ? OldWraps::ERASED : OldWraps::NOT_PROMISED, $status->oldWraps);

        $this->refused(VaultLocked::class, fn () => app(Vault::class)->bytes($file));
        $this->refused(KeepException::class, fn () => $this->turnItOn($this->users['dana']));
        $this->unlockHere($this->users['dana']);
        $this->assertSame('a synthetic document', app(Vault::class)->bytes($file));
    }

    public function test_turned_on_before_any_file_is_stored_the_key_is_never_under_app_key(): void
    {
        $this->turnItOn($this->users['dana']);
        $this->assertSame('passphrase-v1', VaultKey::query()->sole()->wrapping);

        $file = app(Vault::class)->put('the first document');
        $this->assertNotNull($file->sealed_while_locked);
        $this->assertSame(1, $this->unlockHere($this->users['dana']));
        $this->assertSame('the first document', app(Vault::class)->bytes($file->refresh()));
    }

    public function test_changing_it_with_the_old_one_or_the_recovery_key_touches_no_file_and_the_old_one_stops(): void
    {
        $file = app(Vault::class)->put('a synthetic document');
        $recovery = $this->turnItOn($this->users['dana']);
        $row = $file->refresh()->getAttributes();
        $salt = VaultKey::query()->sole()->salt;
        $service = app(Passphrase::class);

        // Changing it with the present one is the owner's, as its page is: a member who knows it is refused, and nothing changes.
        $this->refused(RefusedByRole::class, fn () => $service->change($this->users['luis'], '10.0.0.2', self::PHRASE, 'nine green doors by the sea', 'nine green doors by the sea'));
        $this->assertSame($salt, VaultKey::query()->sole()->salt);

        $service->change($this->users['dana'], '10.0.0.1', self::PHRASE, 'nine green doors by the sea', 'nine green doors by the sea');
        $this->assertNotSame($salt, VaultKey::query()->sole()->salt, 'a new salt');
        $this->assertSame($row, $file->refresh()->getAttributes());
        $this->assertSame(UnlockRefused::WRONG, $this->refused(UnlockRefused::class, fn () => $this->unlockHere($this->users['dana']))->why);
        $this->travel(5)->seconds();
        $this->unlockHere($this->users['dana'], 'nine green doors by the sea');
        $this->lockEveryone();

        // The recovery key still works, and changes it too.
        $service->change($this->users['dana'], '10.0.0.1', strtolower($recovery->text()), 'two slow rivers and a bridge', 'two slow rivers and a bridge', withRecoveryKey: true);
        $this->unlockHere($this->users['dana'], 'two slow rivers and a bridge');
        $this->assertSame('a synthetic document', app(Vault::class)->bytes($file));

        // A wrong current one changes nothing.
        $wrapped = VaultKey::query()->sole()->wrapped_key;
        $this->refused(UnlockRefused::class, fn () => $service->change($this->users['dana'], '10.0.0.1', 'not the passphrase at all', 'four small stones in a row', 'four small stones in a row'));
        $this->assertSame($wrapped, VaultKey::query()->sole()->wrapped_key);
    }

    public function test_a_new_recovery_key_stops_the_old_one_at_once_and_ends_no_unlock(): void
    {
        $file = app(Vault::class)->put('a synthetic document');
        $old = $this->turnItOn($this->users['dana']);
        $service = app(Passphrase::class);
        $this->refused(VaultLocked::class, fn () => $service->newRecoveryKey($this->users['dana']));

        $this->unlockHere($this->users['dana']);
        $mark = app(VaultKeys::class)->passphraseMark();
        $new = $service->newRecoveryKey($this->users['dana']);
        $this->assertSame($mark, app(VaultKeys::class)->passphraseMark());
        $this->assertSame('a synthetic document', app(Vault::class)->bytes($file), 'still unlocked');

        $this->lockEveryone();
        $this->refused(UnlockRefused::class, fn () => app(PassphraseCheck::class)->byRecoveryKey($this->users['dana'], '10.0.0.1', $old->text()));
        $this->travel(5)->seconds();
        $this->assertCount(1, app(PassphraseCheck::class)->byRecoveryKey($this->users['dana'], '10.0.0.1', $new->text()));
    }

    public function test_turning_it_off_goes_back_to_0_6s_form_and_settles_first(): void
    {
        $file = app(Vault::class)->put('a synthetic document');
        $was = array_diff_key(VaultKey::query()->sole()->getAttributes(), array_flip(['wrapped_key', 'rewrapped_at', 'updated_at']));
        $this->turnItOn($this->users['dana']);
        $late = app(Vault::class)->put('added while locked');
        $this->refused(VaultLocked::class, fn () => app(Passphrase::class)->turnOff($this->users['dana']));

        $this->unlockHere($this->users['dana']);
        app(Passphrase::class)->turnOff($this->users['dana']);

        $this->assertSame($was, array_diff_key(VaultKey::query()->sole()->getAttributes(), array_flip(['wrapped_key', 'rewrapped_at', 'updated_at'])));
        $this->assertNull($late->refresh()->sealed_while_locked);
        $this->lockEveryone();
        $this->assertSame('a synthetic document', app(Vault::class)->bytes($file));
        $this->assertSame('added while locked', app(Vault::class)->bytes($late));
        $this->assertFalse(app(Passphrase::class)->status()->on);
        $this->refused(KeepException::class, fn () => $this->unlockHere($this->users['dana']));
    }

    public function test_the_rules_for_a_new_passphrase(): void
    {
        $service = app(Passphrase::class);
        $this->assertSame([], $service->problems(self::PHRASE, self::PHRASE));
        $this->assertSame([], $service->problems('åß∂ƒ åß∂ƒ åß∂ƒ å', 'åß∂ƒ åß∂ƒ åß∂ƒ å'), 'characters are counted, not bytes');
        $this->assertSame(['passphrase' => 'It has 15 characters; it needs at least 16.'], $service->problems('fifteen letters', 'fifteen letters'));
        $this->assertArrayHasKey('passphrase', $service->problems('fifteen letters  ', 'fifteen letters  '));
        $this->assertArrayHasKey('passphrase', $service->problems('', ''));
        $this->assertArrayHasKey('passphrase', $service->problems(str_repeat('a', 2000), str_repeat('a', 2000)));
        $this->assertSame(['again' => 'The two aren\'t the same. Type it again.'], $service->problems(self::PHRASE, self::PHRASE.' '));
        $this->assertStringContainsString('sign-in password', $service->problems(HouseholdRoles::PASSWORD, HouseholdRoles::PASSWORD)['passphrase']);

        $this->turnItOn($this->users['dana']);
        $e = $this->refused(PassphraseRefused::class, fn () => $service->change($this->users['dana'], null, self::PHRASE, 'short', 'short'));
        $this->assertSame(['new_passphrase'], array_keys($e->errors));
        $this->assertSame('If you forget the passphrase and lose the recovery key, your documents can\'t be opened by anyone: not by you, not by Keep, not by anyone who works on it.', Passphrase::KEY_LOSS);
    }

    public function test_only_the_owner_turns_it_on_or_off_and_viewers_never_unlock(): void
    {
        foreach (['luis', 'sam'] as $who) {
            $this->assertSame('owner', $this->refused(RefusedByRole::class, fn () => $this->turnItOn($this->users[$who]))->mark);
        }

        $recovery = $this->turnItOn($this->users['dana']);
        $this->unlockHere($this->users['luis']);

        foreach (['luis', 'sam'] as $who) {
            $this->refused(RefusedByRole::class, fn () => app(Passphrase::class)->turnOff($this->users[$who]));
            $this->refused(RefusedByRole::class, fn () => app(Passphrase::class)->newRecoveryKey($this->users[$who]));
        }

        $this->lockEveryone();

        foreach (['sam', 'elena'] as $who) {
            $this->refused(RefusedByRole::class, fn () => $this->unlockHere($this->users[$who]));
            $this->refused(RefusedByRole::class, fn () => app(VaultUnlock::class)->unlockWithRecoveryKey($this->aRequest(), $this->users[$who], $recovery->text()));
            $this->refused(RefusedByRole::class, fn () => app(Passphrase::class)->change($this->users[$who], null, self::PHRASE, 'nine green doors by the sea', 'nine green doors by the sea'));
        }

        $this->assertSame(0, HistoryEntry::query()->where('action', Action::VAULT_UNLOCK_FAILED)->count());
    }

    public function test_wrong_ones_wait_4_8_and_16_seconds_and_15_minutes_after_ten(): void
    {
        $this->turnItOn($this->users['dana']);
        $try = fn (string $who, string $address, string $phrase = 'not the passphrase at all') => app(PassphraseCheck::class)->byPassphrase($this->users[$who], $address, $phrase);
        $check = app(PassphraseCheck::class);

        foreach ([4, 8, 16, 16, 16, 16, 16, 16, 16, 900, 900] as $i => $wait) {
            $e = $this->refused(UnlockRefused::class, fn () => $try('dana', '10.0.0.1'));
            $this->assertSame([UnlockRefused::WRONG, $wait], [$e->why, $e->waitSeconds], 'wrong number '.($i + 1));

            if ($i === 0) {
                $this->assertSame('That passphrase doesn\'t open the vault. Wait 4 seconds before the next try.', $e->getMessage());
            }

            // Too soon, even with the right one: not looked at, and not counted.
            $this->travel($wait - 1)->seconds();
            $e = $this->refused(UnlockRefused::class, fn () => $try('dana', '10.0.0.1', self::PHRASE));
            $this->assertSame([UnlockRefused::WAIT, 1], [$e->why, $e->waitSeconds]);
            $this->assertSame(1, $check->wait($this->users['dana'], '10.0.0.1'));
            $this->travel(1)->seconds();
            $this->assertSame(0, $check->wait($this->users['dana'], '10.0.0.1'));
        }

        // Per person whatever the address, and per address whoever the person.
        $this->refused(UnlockRefused::class, fn () => $try('dana', '10.0.0.1'));
        $this->assertSame(900, $check->wait($this->users['dana'], '10.9.9.9'));
        $this->assertSame(900, $check->wait($this->users['luis'], '10.0.0.1'));
        $this->assertSame(0, $check->wait($this->users['luis'], '10.9.9.9'));

        // A right one starts it over.
        $this->travel(900)->seconds();
        $this->assertCount(1, $try('dana', '10.0.0.1', self::PHRASE));
        $this->assertSame(4, $this->refused(UnlockRefused::class, fn () => $try('dana', '10.0.0.1'))->waitSeconds);

        // What can't be a recovery key is not a try.
        $this->travel(5)->seconds();
        $this->refused(PassphraseRefused::class, fn () => $check->byRecoveryKey($this->users['dana'], '10.0.0.1', 'ABCD'));
        $this->assertSame(0, $check->wait($this->users['dana'], '10.0.0.1'));
        $this->assertSame(8, $this->refused(UnlockRefused::class, fn () => $check->byRecoveryKey($this->users['dana'], '10.0.0.1', RecoveryKey::make()->text()))->waitSeconds);
    }

    public function test_the_history_names_the_person_and_never_a_secret(): void
    {
        app(Vault::class)->put('a synthetic document');
        $recovery = $this->turnItOn($this->users['dana']);
        $this->refused(UnlockRefused::class, fn () => $this->unlockHere($this->users['luis'], 'not the passphrase at all'));
        $this->travel(5)->seconds();
        $this->unlockHere($this->users['luis']);
        app(VaultUnlock::class)->lock($this->aRequest(), $this->users['luis']);
        app(Passphrase::class)->change($this->users['luis'], null, $recovery->text(), 'nine green doors by the sea', 'nine green doors by the sea', withRecoveryKey: true);
        $this->unlockHere($this->users['dana'], 'nine green doors by the sea');
        $new = app(Passphrase::class)->newRecoveryKey($this->users['dana']);
        app(Passphrase::class)->turnOff($this->users['dana']);

        $entries = HistoryEntry::query()->where('subject_type', 'vault')->orderBy('id')->get();
        $said = array_map(static fn (array $e): string => $e['who'].': '.$e['text']->toHtml(), Describe::entries($entries));
        $this->assertSame([
            'Dana Moreno: Turned on the documents passphrase: 1 file behind it.',
            $this->users['luis']->name.': Typed a passphrase that didn\'t open the vault.',
            $this->users['luis']->name.': Unlocked the vault.',
            $this->users['luis']->name.': Locked the vault.',
            $this->users['luis']->name.': Changed the documents passphrase with the recovery key.',
            'Dana Moreno: Unlocked the vault.',
            'Dana Moreno: Made a new recovery key for the documents. The one before it stopped working.',
            'Dana Moreno: Turned off the documents passphrase.',
        ], $said);

        $all = json_encode(HistoryEntry::query()->toBase()->get());
        foreach ([self::PHRASE, 'not the passphrase', 'nine green doors', $recovery->text(), $new->text(), $recovery->groups()[2].'-'] as $secret) {
            $this->assertFalse(str_contains((string) $all, $secret), 'a secret is in the history');
        }
    }

    public function test_a_public_half_put_there_by_someone_else_is_put_right_and_a_swapped_file_key_does_not_open(): void
    {
        $this->turnItOn($this->users['dana']);
        $right = VaultKey::query()->sole()->public_key;
        $a = app(Vault::class)->put('first added while locked');
        $b = app(Vault::class)->put('second added while locked');

        // One file's sealed key put on another: its two names don't fit.
        StoredFile::query()->whereKey($b->id)->update(['wrapped_file_key' => $a->wrapped_file_key]);
        VaultKey::query()->update(['public_key' => VaultCrypto::publicKey(VaultCrypto::newKey())]);
        $c = app(Vault::class)->put('added under the wrong public half');

        $this->assertSame(1, $this->unlockHere($this->users['dana']));
        $this->assertSame($right, VaultKey::query()->sole()->public_key);
        $this->assertSame('first added while locked', app(Vault::class)->bytes($a->refresh()));
        $this->assertFalse(app(Vault::class)->opens($b->refresh()));
        $this->assertFalse(app(Vault::class)->opens($c->refresh()));

        // Added again, they open.
        $this->assertTrue(app(Vault::class)->opens(app(Vault::class)->put('added under the wrong public half')));
    }
}
