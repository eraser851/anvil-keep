<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksTaxYear;
use App\Http\LockedPage;
use App\Http\SecretFields;
use App\Models\User;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Taxes\DocumentsYear;
use App\Taxes\TaxYears;
use App\Vault\Passphrase;
use App\Vault\PassphraseCheck;
use App\Vault\PassphraseRefused;
use App\Vault\UnlockRefused;
use App\Vault\VaultUnlock;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Unlocking the vault for this session (Keep 0.7, plan section C, H12; mockups
 * documents-locked, documents-unlock-wrong and documents-recover): with the
 * passphrase, or with the recovery key and a new passphrase, and locking it
 * again. For whoever may open files (every route is marked "people:files").
 *
 * The page with the box is Taxes › Documents itself, while the vault is locked.
 * Nothing typed here is ever sent back: the errors say what was wrong, not what
 * was typed.
 */
class VaultUnlockController extends Controller
{
    use PicksTaxYear;

    private const TOO_SOON = 'That was too soon after a wrong try, so it wasn\'t checked.';

    public function __construct(
        private readonly VaultUnlock $unlock,
        private readonly Passphrase $passphrase,
    ) {}

    public function unlock(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $this->unlock->unlock($request, $user, SecretFields::typed($request, 'passphrase'));
        } catch (KeepException $e) {
            return $this->back($request, 'taxes.documents', self::errors($e, 'passphrase'));
        }

        return LockedPage::onwards(LockedPage::after($request), $this->year($request))
            ->with('status', 'The vault is unlocked.')
            ->with('status_detail', 'It locks by itself after 15 minutes without use, when you sign out, and when the app lock locks.');
    }

    /** "Forgotten the passphrase?" */
    public function recovering(Request $request, DocumentsYear $documents, PassphraseCheck $check): View|RedirectResponse
    {
        [$year] = $this->taxYear($request);

        if (! $this->passphrase->isOn() || $this->unlock->isUnlocked()) {
            return redirect()->route('taxes.documents', ['year' => $year]);
        }

        /** @var User $user */
        $user = $request->user();

        return view('taxes.documents-recover', [
            'year' => $year,
            'documents' => $documents->documents($year),
            'after' => LockedPage::after($request),
            'wait' => $check->wait($user, $request->ip()),
        ]);
    }

    public function recover(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $this->unlock->recover($request, $user, SecretFields::typed($request, 'recovery_key'), SecretFields::typed($request, 'new_passphrase'), SecretFields::typed($request, 'new_passphrase_again'));
        } catch (KeepException $e) {
            return $this->back($request, 'taxes.documents.recover', self::errors($e, 'recovery_key'));
        }

        return LockedPage::onwards(LockedPage::after($request), $this->year($request))
            ->with('status', 'The vault is unlocked, and the new passphrase is saved.')
            ->with('status_detail', 'The forgotten one no longer works. The recovery key still does: put it back where it was. Anyone else who had the vault unlocked has to unlock it again.');
    }

    /** "Lock the vault now". */
    public function lock(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->unlock->lock($request, $user);

        return redirect()->route('taxes.documents')->with('status', $this->passphrase->isOn() ? 'The vault is locked.' : 'The documents passphrase is off, so there was nothing to lock.');
    }

    /** @return array<string, string> */
    public static function errors(KeepException $e, string $box, string $again = 'new_passphrase_again'): array
    {
        return match (true) {
            $e instanceof PassphraseRefused => SecretFields::errors($e->errors, $again),
            $e instanceof UnlockRefused => [$box => $e->why === UnlockRefused::WAIT ? self::TOO_SOON.' '.$e->getMessage() : $e->getMessage()],
            default => ['form' => $e->getMessage()],
        };
    }

    /** @param  array<string, string>  $errors */
    private function back(Request $request, string $route, array $errors): RedirectResponse
    {
        return redirect()->route($route, array_filter(['year' => $this->year($request), 'after' => LockedPage::after($request)]))->withErrors($errors);
    }

    private function year(Request $request): int
    {
        return TaxYears::chosen($request->input('year'), (int) DateOnly::today()->format('Y'));
    }
}
