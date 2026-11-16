<?php

namespace App\Http\Controllers;

use App\History\Action;
use App\History\History;
use App\Models\Transaction;
use App\Payees\TidyNames;
use App\Settings\HouseholdSettings;
use App\Support\Show;
use App\Transactions\TransactionService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Settings: the way in to the shared platform's settings pages (General,
 * Appearance, Household, Backups, Updates, Export and About), each its own page
 * as in Anvil Books. General, Household, Backups, Updates and Export are listed
 * for the owner only, as their pages are; About is for everyone, last.
 *
 * Keep 0.2 adds its own household setting (plan decision V5): tidy payee
 * names on import, on by default; existing payees change only if you ask.
 */
class SettingsController extends Controller
{
    public function __invoke(HouseholdSettings $settings): View
    {
        return view('pages.settings', [
            'tidy' => $settings->tidiesPayees(),
            'untidy' => $this->untidy()->count(),
        ]);
    }

    public function payees(Request $request, HouseholdSettings $settings): RedirectResponse
    {
        $before = $settings->tidiesPayees();
        $settings->setTidiesPayees($request->boolean('tidy'));

        if ($before !== $settings->tidiesPayees()) {
            History::record(Action::SETTING_CHANGED, 'setting', null, ['tidy_payees' => $before], ['tidy_payees' => $settings->tidiesPayees()]);
        }

        return redirect()->route('settings')->with('status', $settings->tidiesPayees()
            ? 'Imports now tidy each payee from the bank\'s text.'
            : 'Imports now keep the bank\'s text as the payee.');
    }

    /** Tidy the payees that still show the bank's text, as you asked. */
    public function tidyExisting(): RedirectResponse
    {
        $count = DB::transaction(function (): int {
            $batch = History::batch();
            $count = 0;

            foreach ($this->untidy() as $transaction) {
                $tidy = TidyNames::tidy((string) $transaction->bank_text);
                $before = ['payee' => $transaction->payee];
                $transaction->payee = TransactionService::payee($tidy);
                $transaction->payee_source = Transaction::BY_TIDY;
                $transaction->save();
                History::record(Action::TRANSACTION_EDITED, 'transaction', $transaction->id, $before, ['payee' => $transaction->payee], ['account_id' => $transaction->account_id, 'import_id' => $transaction->import_id, 'batch' => $batch]);
                $count++;
            }

            return $count;
        });

        return redirect()->route('settings')->with('status', $count === 0 ? 'Every payee is already tidy, or yours.' : 'Tidied '.Show::count($count, 'payee').'.')
            ->with('status_detail', $count === 0 ? null : 'The bank\'s text is kept on each one. Payees you named yourself stayed as they were.');
    }

    /**
     * Transactions whose payee is still the bank's text, and whose tidy name differs.
     *
     * @return Collection<int, Transaction>
     */
    private function untidy(): Collection
    {
        return Transaction::query()
            ->whereNotNull('bank_text')
            ->whereColumn('payee', 'bank_text')
            ->where(fn ($q) => $q->whereNull('payee_source')->orWhere('payee_source', Transaction::BY_BANK))
            ->orderBy('id')
            ->get()
            ->filter(function (Transaction $t): bool {
                $tidy = TidyNames::tidy((string) $t->bank_text);

                return $tidy !== '' && $tidy !== $t->payee;
            })
            ->values();
    }
}
