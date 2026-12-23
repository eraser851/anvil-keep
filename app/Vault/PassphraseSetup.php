<?php

namespace App\Vault;

use Anvil\Core\Clock;
use Anvil\Platform\Backup\KdfParams;
use App\Models\User;
use App\People\RefusedByRole;
use App\Support\KeepException;
use Illuminate\Http\Request;
use SensitiveParameter;

/**
 * Turning the passphrase on, in its two steps (Keep 0.7, H11 and H15; mockups
 * vault-setup and vault-recovery): choose it, then see the recovery key and
 * type two groups of it back. Nothing is turned on before the second.
 *
 * Between the two, the passphrase's key and the recovery key are kept as an
 * unlocked vault key is (VaultUnlock): sealed in the session under a key only
 * the browser has. So the recovery key can be shown again after a group typed
 * wrong, printed and downloaded, for 15 minutes; the passphrase itself is
 * kept nowhere.
 */
final class PassphraseSetup
{
    public const COOKIE = 'anvil-keep-vault-setup';

    /** The groups typed back. */
    public const ASKED = [3, 7];

    /** Seconds the second step stays open. */
    public const OPEN_FOR = 900;

    private const KEPT = 'vault_setup';

    public function __construct(
        private readonly Passphrase $passphrase,
        private readonly DerivationTurn $turn,
        private readonly VaultUnlock $unlock,
    ) {}

    /**
     * Step 1.
     *
     * @return RecoveryKey to show; recoveryKey() gives it again
     *
     * @throws PassphraseRefused by field: "passphrase", "again", "understood"
     * @throws RefusedByRole anyone but the owner
     * @throws KeepException it is on already
     * @throws UnlockRefused another passphrase is being checked
     */
    public function choose(Request $request, User $owner, #[SensitiveParameter] string $passphrase, #[SensitiveParameter] string $again, string $understood): RecoveryKey
    {
        $this->passphrase->requireOwner($owner);
        $this->passphrase->requireOff();
        $problems = $this->passphrase->problems($passphrase, $again);

        if (trim($understood) !== Passphrase::UNDERSTAND) {
            $problems['understood'] = 'Type the two words exactly.';
        }

        if ($problems !== []) {
            throw new PassphraseRefused($problems);
        }

        $made = $this->turn->forNew($passphrase);
        $recovery = RecoveryKey::make();
        $id = bin2hex(random_bytes(16));
        $browserKey = VaultCrypto::newKey();

        $request->session()->put(self::KEPT, [
            'id' => $id,
            'until' => Clock::utc()->getTimestamp() + self::OPEN_FOR,
            'salt' => base64_encode($made->salt),
            'opslimit' => $made->cost->opslimit,
            'memlimit' => $made->cost->memlimit,
            'sealed' => VaultCrypto::sealHalf($made->key().$recovery->random(), $browserKey, self::context($id, $owner)),
        ]);
        SplitCookie::send($request, self::COOKIE, $browserKey);
        sodium_memzero($browserKey);

        return $recovery;
    }

    /** The recovery key of a setup under way, to show, print or download; null when there is none, or its time is over. */
    public function recoveryKey(Request $request, User $owner): ?RecoveryKey
    {
        return $this->kept($request, $owner)[1] ?? null;
    }

    /**
     * Step 2: turn it on, and leave this session unlocked.
     *
     * @param  array<int, string>  $typed  group number (ASKED) => what was typed
     *
     * @throws PassphraseRefused by field: "group_3", "group_7"
     * @throws RefusedByRole
     * @throws KeepException the setup's time is over, or see Passphrase::turnOn()
     */
    public function confirm(Request $request, User $owner, #[SensitiveParameter] array $typed): void
    {
        $this->passphrase->requireOwner($owner);
        [$made, $recovery] = $this->kept($request, $owner) ?? throw new KeepException('This recovery key is no longer on screen, so nothing was turned on. Start again: a new one is made.');
        $problems = [];

        foreach (self::ASKED as $number) {
            if (! $recovery->groupIs($number, (string) ($typed[$number] ?? ''))) {
                $problems['group_'.$number] = "That isn't group {$number}. Look again at the key above.";
            }
        }

        if ($problems !== []) {
            throw new PassphraseRefused($problems);
        }

        $keys = $this->passphrase->turnOn($owner, $made, $recovery);
        $this->cancel($request);
        $this->unlock->begin($request, $owner, $keys, 'turning_on');
    }

    /** Leave a setup: nothing was turned on, and its recovery key opens nothing. */
    public function cancel(Request $request): void
    {
        $request->session()->forget(self::KEPT);
        SplitCookie::forget($request, self::COOKIE);
    }

    /** @return array{0: PassphraseKey, 1: RecoveryKey}|null */
    private function kept(Request $request, User $owner): ?array
    {
        $kept = $request->session()->get(self::KEPT);

        if (! is_array($kept)) {
            return null;
        }

        if (Clock::utc()->getTimestamp() >= (int) ($kept['until'] ?? 0)) {
            $this->cancel($request);

            return null;
        }

        $browserKey = SplitCookie::read($request, self::COOKIE);
        $opened = $browserKey === null ? null : VaultCrypto::openHalf((string) $kept['sealed'], $browserKey, self::context((string) $kept['id'], $owner), 32 + VaultCrypto::RECOVERY_BYTES);

        if ($opened === null) {
            return null;
        }

        return [
            new PassphraseKey(substr($opened, 0, 32), (string) base64_decode((string) $kept['salt'], true), new KdfParams((int) $kept['opslimit'], (int) $kept['memlimit'])),
            RecoveryKey::fromRandom(substr($opened, 32)),
        ];
    }

    private static function context(string $id, User $owner): string
    {
        return 'anvil-keep/passphrase-setup/v1|'.$id.'|'.$owner->id;
    }
}
