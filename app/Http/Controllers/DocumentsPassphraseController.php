<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\Transfer\TransferException;
use App\Http\SecretFields;
use App\Models\User;
use App\Support\KeepException;
use App\Support\Show;
use App\Vault\OlderBackups;
use App\Vault\Passphrase;
use App\Vault\PassphraseCheck;
use App\Vault\PassphraseRefused;
use App\Vault\PassphraseSetup;
use App\Vault\PassphraseStatus;
use App\Vault\RecoveryKey;
use App\Vault\Vault;
use App\Vault\VaultUnlock;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Settings › Documents passphrase (Keep 0.7, plan section C, H11, H14 and H15;
 * mockups vault-off, vault-setup, vault-recovery, vault-on and
 * recovery-print): the owner's alone (every route is marked "people:owner").
 *
 * No passphrase and no recovery key is ever put in an address or flashed to
 * the session. A recovery key is on three answers only, each told not to be
 * stored: the page that shows it, its printed sheet and its file. While the
 * passphrase is being turned on, App\Vault\PassphraseSetup gives it again; a
 * new one made later is on the page that answered, whose own forms carry it
 * to the sheet and the file.
 */
class DocumentsPassphraseController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    /** In the session: the page that may make one new recovery key. */
    private const ONCE = 'passphrase.new_key_once';

    private const MISTYPED = 'Type the two words exactly.';

    public function __construct(
        private readonly Passphrase $passphrase,
        private readonly PassphraseSetup $setup,
        private readonly VaultUnlock $unlock,
    ) {}

    public function show(OlderBackups $older): View
    {
        $status = $this->passphrase->status();

        return view($status->on ? 'passphrase.on' : 'passphrase.off', [
            'status' => $status,
            'unlocked' => $this->unlock->isUnlocked(),
            'older' => $older->list(),
        ]);
    }

    /** Step 1 of turning it on. */
    public function create(): View|RedirectResponse
    {
        return $this->passphrase->isOn() ? redirect()->route('passphrase.show') : view('passphrase.set');
    }

    public function choose(Request $request): RedirectResponse
    {
        try {
            $this->setup->choose($request, $this->user($request), SecretFields::typed($request, 'passphrase'), SecretFields::typed($request, 'passphrase_again'), $this->understood($request));
        } catch (KeepException $e) {
            return $this->back('passphrase.create', $request, VaultUnlockController::errors($e, 'passphrase', 'passphrase_again'));
        }

        return redirect()->route('passphrase.recovery-key');
    }

    /** Step 2: the recovery key, and two groups of it typed back. */
    public function recoveryKey(Request $request): Response|RedirectResponse
    {
        $recovery = $this->setup->recoveryKey($request, $this->user($request));

        return $recovery === null ? $this->startAgain() : $this->recoveryPage($recovery);
    }

    public function confirm(Request $request): Response|RedirectResponse
    {
        $user = $this->user($request);
        self::takesItsTime();
        $typed = [];

        foreach (PassphraseSetup::ASKED as $number) {
            $typed[$number] = Str::limit(SecretFields::typed($request, 'recovery_key_group_'.$number), 40, '');
        }

        try {
            $this->setup->confirm($request, $user, $typed);
        } catch (PassphraseRefused $e) {
            $recovery = $this->setup->recoveryKey($request, $user);

            // The answer itself, not a way back to the page: what was typed is part of the key, and goes in no session.
            return $recovery === null ? $this->startAgain() : $this->recoveryPage($recovery, $typed, SecretFields::errors($e->errors, 'passphrase_again'));
        } catch (KeepException $e) {
            $route = match (true) {
                $this->passphrase->isOn() => 'passphrase.show',
                $this->setup->recoveryKey($request, $user) !== null => 'passphrase.recovery-key',
                default => 'passphrase.create',
            };

            return redirect()->route($route)->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('passphrase.show')->with('status', 'The passphrase is on.')
            ->with('status_detail', 'The vault\'s key is now opened only by the passphrase or the recovery key. '.self::behindIt($this->passphrase->status()));
    }

    /** The recovery key on a sheet to print: of the setup under way, or the new one posted by the page that shows it. */
    public function printSheet(Request $request, SettingsStore $settings): Response|RedirectResponse
    {
        $recovery = $this->keyOnScreen($request);

        if ($recovery === null) {
            return $this->noLongerOnScreen();
        }

        return response()->view('passphrase.sheet', [
            'recovery' => $recovery,
            'household' => $settings->business()['name'] ?? null,
            'made' => $this->passphrase->isOn() ? Clock::local($this->passphrase->status()->recoveryMadeAt) : Clock::now(),
            'inSetup' => $request->isMethod('GET'),
        ], 200, self::NO_STORE);
    }

    /** The recovery key as a text file. */
    public function file(Request $request, SettingsStore $settings): Response|RedirectResponse
    {
        $recovery = $this->keyOnScreen($request);

        if ($recovery === null) {
            return $this->noLongerOnScreen();
        }

        $household = $settings->business()['name'] ?? null;
        $made = $this->passphrase->isOn() ? $this->passphrase->status()->recoveryMadeAt : null;
        $lines = [
            'Recovery key for the documents',
            ($household === null ? '' : $household.', ').config('anvil.name').'. Made '.Clock::local($made ?? Clock::utc())->format('F j, Y').'.',
            '',
            $recovery->text(),
            '',
            'This key opens the household\'s documents and attachments if the passphrase is forgotten.',
            'Keep it somewhere safe and apart from the computer. Anyone who has it and a copy of the',
            'data folder can open the documents.',
            '',
            'Letters and digits only; there is no letter I, L, O or U, so 1 and 0 are always digits.',
            '',
            Passphrase::KEY_LOSS,
            '',
            'Making a new recovery key in Settings stops this one working.',
        ];

        return response(implode("\r\n", $lines)."\r\n", 200, self::NO_STORE + [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="documents-recovery-key.txt"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Change the passphrase, with the present one or the recovery key. */
    public function edit(Request $request, PassphraseCheck $check): View|RedirectResponse
    {
        if (! $this->passphrase->isOn()) {
            return redirect()->route('passphrase.show');
        }

        return view('passphrase.change', [
            'withRecoveryKey' => $request->query('with') === 'recovery-key',
            'wait' => $check->wait($this->user($request), $request->ip()),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $withRecoveryKey = $request->input('with') === 'recovery-key';
        $box = $withRecoveryKey ? 'recovery_key' : 'passphrase';
        $new = SecretFields::typed($request, 'new_passphrase');
        $again = SecretFields::typed($request, 'new_passphrase_again');
        self::takesItsTime();

        try {
            $this->requireUnderstood($request, $this->problemsWithNew($new, $again) + (SecretFields::typed($request, $box) !== '' ? [] : [$box => $withRecoveryKey ? 'Type the recovery key.' : 'Type the passphrase.']));
            $this->passphrase->change($this->user($request), $request->ip(), SecretFields::typed($request, $box), $new, $again, $withRecoveryKey);
        } catch (KeepException $e) {
            return $this->back('passphrase.edit', $request, VaultUnlockController::errors($e, $box), $withRecoveryKey ? ['with' => 'recovery-key'] : []);
        }

        return redirect()->route('passphrase.show')->with('status', 'The passphrase was changed.')
            ->with('status_detail', 'The old one no longer works; the recovery key still does. The vault was locked for everyone who had it unlocked, you too: the new passphrase unlocks it.');
    }

    /** Asks first. The page can make one key: sent again, it makes no other (that would stop the one just printed). */
    public function confirmNewKey(Request $request, Vault $vault): View|RedirectResponse
    {
        if (! $this->passphrase->isOn()) {
            return redirect()->route('passphrase.show');
        }

        $vault->requireUnlocked();
        $request->session()->put(self::ONCE, $once = Str::random(40));

        return view('passphrase.new-key-confirm', ['once' => $once, 'made' => $this->passphrase->status()->recoveryMadeAt]);
    }

    public function makeNewKey(Request $request, Vault $vault): Response|RedirectResponse
    {
        if (! $this->passphrase->isOn()) {
            return redirect()->route('passphrase.show');
        }

        $vault->requireUnlocked();
        $once = $request->session()->pull(self::ONCE);

        if (! is_string($once) || ! hash_equals($once, SecretFields::typed($request, 'once'))) {
            return redirect()->route('passphrase.new-key')->withErrors(['form' => 'That page had made its recovery key already, so no other was made. If you didn\'t keep it, make a new one here.']);
        }

        self::takesItsTime();

        try {
            $recovery = $this->passphrase->newRecoveryKey($this->user($request));
        } catch (KeepException $e) {
            return redirect()->route('passphrase.show')->withErrors(['form' => $e->getMessage()]);
        }

        return response()->view('passphrase.new-key', ['recovery' => $recovery], 200, self::NO_STORE);
    }

    public function confirmOff(Request $request, PassphraseCheck $check): View|RedirectResponse
    {
        return $this->passphrase->isOn()
            ? view('passphrase.turn-off', ['wait' => $check->wait($this->user($request), $request->ip())])
            : redirect()->route('passphrase.show');
    }

    /** With the present passphrase, which unlocks the vault first: turning it off needs its key. */
    public function turnOff(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        self::takesItsTime();

        try {
            $this->requireUnderstood($request, SecretFields::typed($request, 'passphrase') !== '' ? [] : ['passphrase' => 'Type the passphrase.']);
            $this->unlock->unlock($request, $user, SecretFields::typed($request, 'passphrase'));
            $this->passphrase->turnOff($user);
        } catch (KeepException $e) {
            return $this->back('passphrase.off', $request, VaultUnlockController::errors($e, 'passphrase'));
        }

        return redirect()->route('passphrase.show')->with('status', 'The passphrase is off.')
            ->with('status_detail', 'The documents open without it again, and the recovery key opens nothing any more: you can throw it away.');
    }

    /** The backups from before the passphrase, and what keeping them means (H14). */
    public function olderBackups(OlderBackups $older, KeySource $backupKey): View|RedirectResponse
    {
        $files = $older->list();

        return $files === [] ? redirect()->route('passphrase.show') : view('passphrase.older-backups', ['older' => $files, 'hasBackupKey' => $backupKey->isSet()]);
    }

    /** Removes them, once a backup made since is known to be good: one is made now when there is none. */
    public function removeOlderBackups(Request $request, OlderBackups $older, BackupService $backups): RedirectResponse
    {
        if ($older->list() === []) {
            return redirect()->route('passphrase.show')->with('status', 'There is no backup from before the passphrase, so nothing was removed.');
        }

        self::takesItsTime();

        try {
            $made = $older->checkedSince() === null ? $backups->backup('manual', prune: false) : null;
            $result = $older->remove($this->user($request));
        } catch (KeepException|BackupException|TransferException $e) {
            return redirect()->route('passphrase.older-backups')->withErrors(['form' => $e->getMessage()]);
        }

        if ($result['failed'] !== []) {
            return redirect()->route('passphrase.older-backups')->withErrors(['form' => ($result['removed'] === [] ? 'None could be removed: ' : Show::count(count($result['removed']), 'was removed', 'were removed').', but not these: ').implode(', ', $result['failed']).'. Something may be using them. Close it, then try again.']);
        }

        return redirect()->route('passphrase.show')->with('status', Show::count(count($result['removed']), 'older backup was', 'older backups were').' removed.')
            ->with('status_detail', ($made === null ? 'A backup made since the passphrase was turned on was checked first.' : 'A new backup was made and checked first: '.$made->name.'.').' Copies you keep anywhere else are still as they were.');
    }

    /** @param  array<int, string>  $typed  @param  array<string, string>  $errors */
    private function recoveryPage(RecoveryKey $recovery, array $typed = [], array $errors = []): Response
    {
        return response()->view('passphrase.recovery-key', ['recovery' => $recovery, 'typed' => $typed, 'wrong' => $errors], 200, self::NO_STORE);
    }

    /** The key of the setup under way, or the one in the form when it is the one in use. */
    private function keyOnScreen(Request $request): ?RecoveryKey
    {
        $user = $this->user($request);

        if (! $request->filled('recovery_key')) {
            return $this->setup->recoveryKey($request, $user);
        }

        $posted = RecoveryKey::read(SecretFields::typed($request, 'recovery_key'));

        return $posted !== null && $this->passphrase->isRecoveryKey($user, $posted) ? $posted : null;
    }

    private function noLongerOnScreen(): RedirectResponse
    {
        return redirect()->route('passphrase.show')->withErrors(['form' => 'That recovery key is no longer on screen, so there is nothing to print or save. '.($this->passphrase->isOn() ? 'If you didn\'t keep it, make a new one.' : 'Set a passphrase to make one.')]);
    }

    private function startAgain(): RedirectResponse
    {
        return $this->passphrase->isOn()
            ? redirect()->route('passphrase.show')
            : redirect()->route('passphrase.create')->withErrors(['form' => 'The recovery key was on screen for 15 minutes, or was never made, so nothing was turned on. Start again: a new one is made.']);
    }

    /** @return array<string, string> */
    private function problemsWithNew(#[\SensitiveParameter] string $new, #[\SensitiveParameter] string $again): array
    {
        $problems = $this->passphrase->problems($new, $again);

        return array_filter(['new_passphrase' => $problems['passphrase'] ?? null, 'new_passphrase_again' => $problems['again'] ?? null]);
    }

    /**
     * @param  array<string, string>  $problems  what else is wrong, by box
     *
     * @throws PassphraseRefused
     */
    private function requireUnderstood(Request $request, array $problems): void
    {
        if (trim($this->understood($request)) !== Passphrase::UNDERSTAND) {
            $problems['understood'] = self::MISTYPED;
        }

        if ($problems !== []) {
            throw new PassphraseRefused($problems);
        }
    }

    /**
     * Back to the form: only the two words are filled in again.
     *
     * @param  array<string, string>  $errors
     * @param  array<string, string>  $query
     */
    private function back(string $route, Request $request, array $errors, array $query = []): RedirectResponse
    {
        return redirect()->route($route, $query)->withInput(['understood' => Str::limit($this->understood($request), 60, '')])->withErrors($errors);
    }

    private function understood(Request $request): string
    {
        return SecretFields::typed($request, 'understood');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private static function behindIt(PassphraseStatus $status): string
    {
        return $status->documents === 0
            ? 'Every document and attachment is behind it, and each one you add from now on.'
            : Show::count($status->documents, 'document').' and every attachment are behind it.';
    }

    /** The database file may be written anew, or a backup made: longer than a web request is usually allowed. */
    private static function takesItsTime(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        ignore_user_abort(true);
    }
}
